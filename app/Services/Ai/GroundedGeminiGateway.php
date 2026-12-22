<?php

namespace App\Services\Ai;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils as Promises;
use GuzzleHttp\Utils;
use Illuminate\Http\Client\Promises\LazyPromise;
use Illuminate\Http\Client\Response;
use Laravel\Ai\Gateway\Gemini\GeminiGateway;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Providers\GeminiProvider;
use Throwable;

/**
 * laravel/ai's Gemini gateway for the search: its request, its address and its errors, several questions at once, and the raw
 * answers. The SDK sends one question at a time, turns grounding metadata into citations and drops the rest: which queries
 * Google ran, the sentence each page supports, and usage fields it does not map (toolUsePromptTokenCount, thoughtsTokenCount
 * as output).
 */
class GroundedGeminiGateway extends GeminiGateway
{
    /**
     * Each question is answered or fails on its own: a failure takes its answer's place.
     *
     * @param  array<int, string>  $prompts
     * @param  array<int, mixed>  $tools
     * @return array<int, array<string, mixed>|Throwable> by the keys of the questions
     */
    public function answers(GeminiProvider $provider, string $model, string $instructions, array $prompts, array $tools, TextGenerationOptions $options, int $timeout): array
    {
        $step = new StepContext(stepNumber: 0, isFinalStep: true);
        // As Laravel's own pool does it: one handler carries all transfers, and a request that would leave only
        // when somebody waits for it (LazyPromise) is sent at once. Without that they went out one after another.
        $handler = Utils::chooseHandler();
        $sent = array_map(function (string $prompt) use ($provider, $model, $instructions, $tools, $options, $timeout, $step, $handler): PromiseInterface {
            try {
                $request = $this->client($provider, $timeout)->setHandler($handler)->async()->post("models/{$model}:generateContent",
                    $this->buildStepBody($provider, $model, $instructions, [new UserMessage($prompt)], $tools, null, $options, $step));

                return $request instanceof LazyPromise ? $request->buildPromise() : $request;
            } catch (Throwable $failure) {
                return Create::rejectionFor($failure);
            }
        }, $prompts);

        return array_map(function (array $settled) use ($provider): array|Throwable {
            $answer = $settled['value'] ?? $settled['reason'];
            try {
                $data = $this->withErrorHandling($provider->name(), fn (): Response => $answer instanceof Response ? $answer : throw $answer)->json();
                $this->validateTextResponse($data);

                return $data;
            } catch (Throwable $failure) {
                return $failure;
            }
        }, Promises::settle($sent)->wait());
    }
}
