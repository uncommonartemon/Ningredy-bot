<?php

namespace App\Services\Ai;

use Laravel\Ai\Gateway\Gemini\GeminiGateway;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Providers\Provider;

/**
 * laravel/ai's Gemini gateway, keeping the raw answer. The SDK turns grounding
 * metadata into citations and drops the rest: which queries Google ran, the
 * sentence each page supports, and usage fields it does not map
 * (toolUsePromptTokenCount, thoughtsTokenCount as output). The search needs
 * them, the same way ActivityAwareOpenAiGateway keeps OpenAI's stream evidence.
 */
class GroundedGeminiGateway extends GeminiGateway
{
    /** @var array<string, mixed> */
    private array $lastResponse = [];

    protected function parseTextResponse(array $data, Provider $provider, string $model, bool $structured): StepResponse
    {
        $this->lastResponse = $data;

        return parent::parseTextResponse($data, $provider, $model, $structured);
    }

    /** @return array<string, mixed> */
    public function lastResponse(): array
    {
        return $this->lastResponse;
    }
}
