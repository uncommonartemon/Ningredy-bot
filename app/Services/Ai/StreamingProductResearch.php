<?php

namespace App\Services\Ai;

use App\Ai\Agents\ProductImageDiscoveryAgent;
use App\Ai\Agents\ProductResearchAgent;
use App\Ai\Tools\AnswersTogether;
use App\Exceptions\ProductSearchCancelled;
use App\Services\ProductSearch\Research\InvalidResearchResponse;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Str;
use JsonException;
use Laravel\Ai\Ai;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Providers\Provider;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Laravel\Ai\Streaming\Events\Error;
use Laravel\Ai\Streaming\Events\StreamEvent;
use Laravel\Ai\Streaming\Events\ToolResult as ToolResultEvent;
use Laravel\Ai\ToolChoice;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use RuntimeException;
use Throwable;

class StreamingProductResearch
{
    /**
     * Round trips one answer may take while its tools are ours (SearchGoogle,
     * ReadWebPage). The tools cap their own calls; this only guarantees an end.
     */
    private const int MAX_TOOL_STEPS = 30;

    /** Time kept for the final answer: a research card of 16,000 tokens takes minutes to write. */
    private const int ANSWER_RESERVE_SECONDS = 150;

    /** @param (Closure(int): ActivityAwareOpenAiGateway)|null $gatewayFactory */
    public function __construct(
        private readonly ?Closure $gatewayFactory = null,
        private readonly ?OpenAiHeavyOperationGate $heavyOperationGate = null,
    ) {}

    /**
     * Run the same agent, Web Search tool and strict schema as prompt(), but
     * consume Responses API SSE events so network inactivity is observable.
     *
     * @param  (callable(StreamEvent): void)|null  $onActivity
     */
    public function prompt(
        ProductResearchAgent|ProductImageDiscoveryAgent $agent,
        string $prompt,
        string $providerName,
        string $model,
        int $hardTimeoutSeconds,
        int $idleTimeoutSeconds,
        ?callable $onActivity = null,
        ?callable $onWait = null,
    ): AgentResponse {
        if ($agent::isFaked() || $providerName !== 'openai') {
            return $agent->prompt(
                $prompt,
                provider: $providerName,
                model: $model,
                timeout: $hardTimeoutSeconds,
            );
        }

        return ($this->heavyOperationGate ?? app(OpenAiHeavyOperationGate::class))->run(
            $providerName,
            $hardTimeoutSeconds,
            function () use ($agent, $prompt, $providerName, $model, $hardTimeoutSeconds, $idleTimeoutSeconds, $onActivity): AgentResponse {
                $started = microtime(true);
                try {
                    return $this->promptOpenAi($agent, $prompt, $providerName, $model, $hardTimeoutSeconds, $idleTimeoutSeconds, $onActivity);
                } catch (GoogleSearchUnavailable $unavailable) {
                    // Gemini could not search (decision of 2026-11-27: never silent, never fatal).
                    // SearchGoogle wrote the cause to the journal and put this request on OpenAI's
                    // own search, so the agent now builds its present tools and instructions; the
                    // same answer is asked again that way, once, in the time left. The tokens of
                    // the abandoned attempt stay in the usage.
                    $left = max(60, $hardTimeoutSeconds - (int) (microtime(true) - $started));

                    return $this->promptOpenAi($agent, $prompt, $providerName, $model, $left, $idleTimeoutSeconds, $onActivity,
                        $unavailable->spentUsage);
                }
            },
            $onWait,
        );
    }

    /** @param  array<string, int>|null  $carriedUsage  usage of an abandoned attempt of the same answer */
    private function promptOpenAi(
        ProductResearchAgent|ProductImageDiscoveryAgent $agent,
        string $prompt,
        string $providerName,
        string $model,
        int $hardTimeoutSeconds,
        int $idleTimeoutSeconds,
        ?callable $onActivity,
        ?array $carriedUsage = null,
    ): AgentResponse {

        $provider = Ai::textProviderFor($agent, $providerName);

        if (! $provider instanceof Provider) {
            throw new RuntimeException("Provider [{$providerName}] cannot use the OpenAI streaming gateway.");
        }

        $invocationId = (string) Str::uuid7();
        $gateway = $this->makeGateway($idleTimeoutSeconds);
        $schema = $agent->schema(new JsonSchemaTypeFactory);
        $instructions = (string) $agent->instructions();
        $tools = [...$agent->tools()];
        // OpenAI's own web search runs inside one response. Tools of ours (Google through
        // Gemini, the page reader) need round trips: the steps of laravel/ai's
        // TextGenerationLoop, kept here so every step stays observable and bounded.
        $functionTools = array_values(array_filter($tools, fn (mixed $tool): bool => $tool instanceof Tool));
        $options = TextGenerationOptions::forAgent($agent);
        $messages = [new UserMessage($prompt)];
        $deadline = microtime(true) + $hardTimeoutSeconds;
        $spent = $carriedUsage;
        $toolTrace = [];

        for ($stepNumber = 0; ; $stepNumber++) {
            $answerNow = $functionTools !== []
                && ($stepNumber + 1 >= self::MAX_TOOL_STEPS || $deadline - microtime(true) < self::ANSWER_RESERVE_SECONDS);
            $stream = $gateway->generateStreamStep(
                $invocationId,
                $provider,
                $model,
                $instructions,
                $messages,
                $tools,
                $schema,
                $answerNow ? $this->answerWithoutTools($options) : $options,
                $functionTools === [] ? $hardTimeoutSeconds : max(30, (int) ceil($deadline - microtime(true))),
                new StepContext(stepNumber: $stepNumber, isFinalStep: $functionTools === [] || $answerNow),
            );

            try {
                foreach ($stream as $event) {
                    $onActivity?->__invoke($event);

                    if ($event instanceof Error) {
                        $evidence = $this->withTrace([...$gateway->researchEvidence(), 'provider_error_message' => $event->message], $toolTrace);
                        throw new InvalidResearchResponse('provider_failed', $evidence,
                            self::addUsage($spent, $evidence['usage'] ?? null), $invocationId, recoverable: false);
                    }
                }

                $step = $stream->getReturn();
            } catch (Throwable $exception) {
                if ($exception instanceof ProductSearchCancelled || $exception instanceof InvalidResearchResponse) {
                    throw $exception;
                }
                $evidence = $this->withTrace($gateway->researchEvidence(), $toolTrace);
                if (($evidence['raw_text'] ?? '') !== '' || ($evidence['output_items'] ?? []) !== []) {
                    throw new InvalidResearchResponse('stream_interrupted', $evidence,
                        self::addUsage($spent, $evidence['usage'] ?? null), $invocationId, previous: $exception);
                }
                if ($this->isIdleTimeout($exception)) {
                    throw new ProductResearchIdleTimeoutException(
                        "Web Search не присылал данных {$idleTimeoutSeconds} сек. и был остановлен как зависший.",
                        previous: $exception,
                    );
                }

                throw $exception;
            }

            $evidence = $gateway->researchEvidence();
            if ($functionTools !== [] && ! $answerNow && $step instanceof StepResponse
                && $step->finishReason === FinishReason::ToolCalls && $step->toolCalls !== []
                && ($evidence['response_status'] ?? 'completed') === 'completed') {
                $spent = self::addUsage($spent, $evidence !== [] ? ($evidence['usage'] ?? null) : $step->usage->toArray());
                try {
                    $results = $this->runTools($step->toolCalls, $functionTools, $onActivity, $invocationId);
                } catch (GoogleSearchUnavailable $unavailable) {
                    throw $unavailable->spending($spent);
                }
                foreach ($results as $result) {
                    $toolTrace[] = $this->traceOf($result);
                }
                $messages[] = new AssistantMessage($step->text, collect($step->toolCalls), $step->providerContentBlocks);
                $messages[] = new ToolResultMessage(collect($results));

                continue;
            }

            break;
        }

        $evidence = $this->withTrace($evidence, $toolTrace);
        $usage = self::addUsage($spent, $evidence !== [] ? ($evidence['usage'] ?? null) : ($step instanceof StepResponse ? $step->usage->toArray() : null));
        $text = (string) ($evidence['final_text'] ?? ($step instanceof StepResponse ? $step->text : ($evidence['raw_text'] ?? '')));
        $evidence['raw_text'] = $text;
        if (! empty($evidence['refusal']) || ($evidence['incomplete_reason'] ?? '') === 'content_filter') {
            throw new InvalidResearchResponse('provider_refusal', $evidence, $usage, $invocationId, recoverable: false);
        }
        if (($evidence['response_status'] ?? '') === 'failed') {
            throw new InvalidResearchResponse('provider_failed', $evidence, $usage, $invocationId, recoverable: false);
        }
        // The provider closed the response without reading the request: no input token, no
        // output, nothing streamed. A repair asks the same of the same account and gets the
        // same (live, 2026-11-01: four searches on another machine, eight identical one-second
        // "incomplete" answers; the same prompt ran in 75 s on our account). The product is
        // not the cause, and the operator is told so instead of "the reason is not logged".
        if (($evidence['response_status'] ?? 'completed') !== 'completed' && is_array($usage)
            && (int) ($usage['prompt_tokens'] ?? -1) === 0 && (int) ($usage['completion_tokens'] ?? -1) === 0
            && trim($text) === '' && ($evidence['output_items'] ?? []) === []) {
            throw new InvalidResearchResponse('provider_unread', $evidence, $usage, $invocationId, recoverable: false);
        }
        if (! $step instanceof StepResponse
            || $step->finishReason !== FinishReason::Stop
            || (array_key_exists('response_status', $evidence) && $evidence['response_status'] !== 'completed')) {
            throw new InvalidResearchResponse('stream_incomplete', $evidence, $usage, $invocationId);
        }

        try {
            $structured = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidResearchResponse('invalid_json', $evidence, $usage, $invocationId, previous: $exception);
        }

        if (! is_array($structured) || array_is_list($structured)) {
            throw new InvalidResearchResponse('invalid_object', $evidence, $usage, $invocationId);
        }

        return new StructuredAgentResponse(
            $invocationId,
            $structured,
            $text,
            $spent === null ? $step->usage : self::usageObject(self::addUsage($spent, $step->usage->toArray())),
            $step->meta,
        );
    }

    /**
     * The tool calls of one step, in order. A tool that breaks answers the model
     * with the reason instead of ending the research; cancellation and a failed
     * Google search are not answers and go up.
     *
     * @param  list<ToolCall>  $toolCalls
     * @param  list<Tool>  $tools
     * @return list<ToolResult>
     */
    private function runTools(array $toolCalls, array $tools, ?callable $onActivity, string $invocationId): array
    {
        foreach ($tools as $tool) {
            if ($tool instanceof AnswersTogether) {
                try {
                    $tool->prepare(collect($toolCalls)->where('name', ToolNameResolver::resolve($tool))
                        ->map(fn (ToolCall $call): Request => new Request($call->arguments))->values()->all());
                } catch (Throwable $exception) {
                    // Only a head start: every call is still answered below, one after another.
                    report($exception);
                }
            }
        }
        $results = [];
        foreach ($toolCalls as $call) {
            $tool = collect($tools)->first(fn (Tool $tool): bool => ToolNameResolver::resolve($tool) === $call->name);
            try {
                $output = $tool === null
                    ? (string) json_encode(['ok' => false, 'error' => 'There is no tool named '.$call->name.'.'])
                    : (string) $tool->handle(new Request($call->arguments));
            } catch (GoogleSearchUnavailable|ProductSearchCancelled $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                report($exception);
                $output = (string) json_encode(['ok' => false, 'error' => 'The tool failed: '.mb_substr($exception->getMessage(), 0, 300)],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            }
            $result = new ToolResult($call->id, $call->name, $call->arguments, $output, $call->resultId);
            $onActivity?->__invoke((new ToolResultEvent(strtolower((string) Str::uuid7()), $result, true, null, time()))
                ->withInvocationId($invocationId));
            $results[] = $result;
        }

        return $results;
    }

    /**
     * What a repair needs of the tool calls: the queries and the pages, not the page texts.
     *
     * @return array<string, mixed>
     */
    private function traceOf(ToolResult $result): array
    {
        $output = json_decode((string) $result->result, true);
        $output = is_array($output) ? $output : [];

        return array_filter([
            'tool' => $result->name,
            'query' => $result->arguments['query'] ?? null,
            'url' => $result->arguments['url'] ?? null,
            'pages' => isset($output['results']) && is_array($output['results'])
                ? array_values(array_map(fn (mixed $page): string => (string) ($page['url'] ?? ''), $output['results'])) : null,
            'fetched' => $output['fetched'] ?? null,
            'error' => $output['error'] ?? $output['reason'] ?? null,
        ], fn (mixed $value): bool => $value !== null);
    }

    /** @param array<string, mixed> $evidence @return array<string, mixed> */
    private function withTrace(array $evidence, array $toolTrace): array
    {
        return $toolTrace === [] ? $evidence : [...$evidence, 'tool_calls' => $toolTrace];
    }

    /** The last step has to answer: tool_choice none, as laravel/ai's loop stops at its step budget. */
    private function answerWithoutTools(TextGenerationOptions $options): TextGenerationOptions
    {
        return new TextGenerationOptions(
            maxSteps: $options->maxSteps,
            maxTokens: $options->maxTokens,
            temperature: $options->temperature,
            agent: $options->agent,
            topP: $options->topP,
            toolChoice: new ToolChoice(ToolChoice::none),
        );
    }

    /**
     * @param  array<string, int>|null  $spent
     * @param  array<string, int>|null  $more
     * @return array<string, int>|null
     */
    private static function addUsage(?array $spent, ?array $more): ?array
    {
        if ($spent === null || $more === null) {
            return $spent ?? $more;
        }
        foreach ($more as $key => $value) {
            $spent[$key] = (int) ($spent[$key] ?? 0) + (int) $value;
        }

        return $spent;
    }

    /** @param array<string, int>|null $usage */
    private static function usageObject(?array $usage): Usage
    {
        return new Usage(
            (int) ($usage['prompt_tokens'] ?? 0),
            (int) ($usage['completion_tokens'] ?? 0),
            (int) ($usage['cache_write_input_tokens'] ?? 0),
            (int) ($usage['cache_read_input_tokens'] ?? 0),
            (int) ($usage['reasoning_tokens'] ?? 0),
        );
    }

    protected function makeGateway(int $idleTimeoutSeconds): ActivityAwareOpenAiGateway
    {
        if ($this->gatewayFactory !== null) {
            return ($this->gatewayFactory)($idleTimeoutSeconds);
        }

        return new ActivityAwareOpenAiGateway(app(Dispatcher::class), $idleTimeoutSeconds);
    }

    private function isIdleTimeout(Throwable $exception): bool
    {
        $message = mb_strtolower($exception->getMessage());

        return str_contains($message, 'operation too slow')
            || str_contains($message, 'less than 1 bytes/sec')
            || str_contains($message, 'read timeout');
    }
}
