<?php

namespace App\Services\Llm;

use App\Services\Llm\Contracts\LlmDriver;
use App\Services\Llm\Drivers\AnthropicDriver;
use App\Services\Llm\Drivers\GeminiDriver;
use App\Services\Llm\Drivers\OllamaDriver;
use App\Services\Llm\Drivers\OpenAiDriver;
use App\Services\Llm\Exceptions\LlmProviderException;

class LlmClient
{
    public function __construct(private readonly TokenBudgetGuard $budgetGuard) {}

    public function complete(
        string $systemPrompt,
        string $userPrompt,
        ?string $episodeId = null,
        bool $jsonMode = true,
    ): LlmResponse {
        $estimatedPromptTokens = $this->estimateTokens($systemPrompt."\n".$userPrompt);
        $this->budgetGuard->assertWithinBudget($episodeId, $estimatedPromptTokens);

        $driver = $this->resolveChatDriver();
        $response = $driver->chat($systemPrompt, $userPrompt, $jsonMode);

        $tokensUsed = $response->totalTokens > 0
            ? $response->totalTokens
            : ($estimatedPromptTokens + $this->estimateTokens($response->content));

        $this->budgetGuard->recordUsage($episodeId, $tokensUsed);

        return $response;
    }

    public function embed(string $text, ?string $episodeId = null): EmbeddingResponse
    {
        $estimatedTokens = $this->estimateTokens($text);
        $this->budgetGuard->assertWithinBudget($episodeId, $estimatedTokens);

        $driver = $this->resolveEmbedDriver();
        $response = $driver->embed($text);

        $expectedDims = (int) config('triage.llm.embedding_dimensions', 768);
        $actualDims = count($response->vector);
        if ($actualDims !== $expectedDims) {
            throw new LlmProviderException(
                "Expected {$expectedDims}-dimensional embedding from {$response->driver}, got {$actualDims}."
            );
        }

        $tokensUsed = $response->tokens > 0 ? $response->tokens : $estimatedTokens;
        $this->budgetGuard->recordUsage($episodeId, $tokensUsed);

        return $response;
    }

    public function configuredDriver(): ?string
    {
        $raw = config('triage.llm.driver');
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = strtolower(trim($raw));
        if ($trimmed === '' || $trimmed === 'none') {
            return null;
        }

        return $trimmed;
    }

    public function isConfigured(): bool
    {
        return $this->configuredDriver() !== null;
    }

    private function resolveChatDriver(): LlmDriver
    {
        $driverName = $this->configuredDriver();
        if ($driverName === null) {
            throw new LlmProviderException(
                'No LLM driver configured. Set LLM_DRIVER in .env or run ./scripts/add-local-llm.sh <qwen|deepseek|ollama>.'
            );
        }

        return $this->makeDriver($driverName);
    }

    private function resolveEmbedDriver(): LlmDriver
    {
        $configured = config('triage.llm.embed_driver');
        $chatDriver = $this->configuredDriver();

        if (is_string($configured) && trim($configured) !== '') {
            $driverName = strtolower(trim($configured));
        } elseif ($chatDriver === null) {
            throw new LlmProviderException(
                'No LLM driver configured. Set LLM_DRIVER in .env or run ./scripts/add-local-llm.sh <qwen|deepseek|ollama>.'
            );
        } elseif ($chatDriver === 'anthropic') {
            $driverName = 'ollama';
        } else {
            $driverName = $chatDriver;
        }

        return $this->makeDriver($driverName);
    }

    private function makeDriver(string $name): LlmDriver
    {
        $timeout = (int) config('triage.llm.timeout', 120);
        $dimensions = (int) config('triage.llm.embedding_dimensions', 768);
        $cfg = (array) config("triage.llm.drivers.{$name}", []);

        return match ($name) {
            'ollama' => new OllamaDriver(
                baseUrl: (string) ($cfg['base_url'] ?? 'http://127.0.0.1:11434'),
                chatModel: (string) ($cfg['chat_model'] ?? 'qwen2.5-coder'),
                embedModel: (string) ($cfg['embed_model'] ?? 'nomic-embed-text'),
                timeout: $timeout,
            ),
            'openai' => new OpenAiDriver(
                baseUrl: (string) ($cfg['base_url'] ?? 'https://api.openai.com/v1'),
                apiKey: $cfg['api_key'] ?? null,
                chatModel: (string) ($cfg['chat_model'] ?? 'gpt-4o-mini'),
                embedModel: (string) ($cfg['embed_model'] ?? 'text-embedding-3-small'),
                dimensions: $dimensions,
                timeout: $timeout,
                driverName: 'openai',
                embedBaseUrl: $cfg['embed_base_url'] ?? null,
            ),
            'qwen' => new OpenAiDriver(
                baseUrl: (string) ($cfg['base_url'] ?? 'https://dashscope-intl.aliyuncs.com/compatible-mode/v1'),
                apiKey: $cfg['api_key'] ?? null,
                chatModel: (string) ($cfg['chat_model'] ?? 'qwen2.5-coder-32b-instruct'),
                embedModel: (string) ($cfg['embed_model'] ?? 'text-embedding-v3'),
                dimensions: $dimensions,
                timeout: $timeout,
                driverName: 'qwen',
                embedBaseUrl: $cfg['embed_base_url'] ?? null,
            ),
            'deepseek' => new OpenAiDriver(
                baseUrl: (string) ($cfg['base_url'] ?? 'https://api.deepseek.com/v1'),
                apiKey: $cfg['api_key'] ?? null,
                chatModel: (string) ($cfg['chat_model'] ?? 'deepseek-chat'),
                embedModel: (string) ($cfg['embed_model'] ?? 'nomic-embed-text'),
                dimensions: $dimensions,
                timeout: $timeout,
                driverName: 'deepseek',
                embedBaseUrl: $cfg['embed_base_url'] ?? null,
            ),
            'anthropic' => new AnthropicDriver(
                baseUrl: (string) ($cfg['base_url'] ?? 'https://api.anthropic.com/v1'),
                apiKey: $cfg['api_key'] ?? null,
                chatModel: (string) ($cfg['chat_model'] ?? 'claude-sonnet-4-20250514'),
                timeout: $timeout,
            ),
            'gemini' => new GeminiDriver(
                baseUrl: (string) ($cfg['base_url'] ?? 'https://generativelanguage.googleapis.com/v1beta'),
                apiKey: $cfg['api_key'] ?? null,
                chatModel: (string) ($cfg['chat_model'] ?? 'gemini-2.5-flash'),
                embedModel: (string) ($cfg['embed_model'] ?? 'text-embedding-004'),
                dimensions: $dimensions,
                timeout: $timeout,
            ),
            default => throw new LlmProviderException("Unsupported LLM driver: {$name}"),
        };
    }

    private function estimateTokens(string $text): int
    {
        $length = strlen(trim($text));

        return $length === 0 ? 0 : max(1, (int) ceil($length / 4));
    }
}
