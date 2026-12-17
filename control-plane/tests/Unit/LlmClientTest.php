<?php

namespace Tests\Unit;

use App\Services\Llm\Contracts\BudgetStore;
use App\Services\Llm\Exceptions\LlmProviderException;
use App\Services\Llm\Exceptions\TokenBudgetExceededException;
use App\Services\Llm\LlmClient;
use App\Services\Llm\TokenBudgetGuard;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LlmClientTest extends TestCase
{
    public function test_supports_ollama_openai_anthropic_and_gemini_drivers(): void
    {
        $vector = array_fill(0, 768, 0.01);

        Http::fake([
            '127.0.0.1:11434/api/chat' => Http::response([
                'message' => ['content' => '{"summary":"ollama ok"}'],
                'prompt_eval_count' => 10,
                'eval_count' => 5,
            ]),
            '127.0.0.1:11434/api/embed' => Http::response([
                'embeddings' => [$vector],
                'prompt_eval_count' => 8,
            ]),
            'api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => '{"summary":"openai ok"}']]],
                'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 6, 'total_tokens' => 18],
            ]),
            'api.openai.com/v1/embeddings' => Http::response([
                'data' => [['embedding' => $vector]],
                'usage' => ['total_tokens' => 9],
            ]),
            'api.anthropic.com/v1/messages' => Http::response([
                'content' => [['text' => '{"summary":"anthropic ok"}']],
                'usage' => ['input_tokens' => 14, 'output_tokens' => 7],
            ]),
            'generativelanguage.googleapis.com/*' => function ($request) use ($vector) {
                if (str_contains($request->url(), ':embedContent')) {
                    return Http::response([
                        'embedding' => ['values' => $vector],
                    ]);
                }

                return Http::response([
                    'candidates' => [['content' => ['parts' => [['text' => '{"summary":"gemini ok"}']]]]],
                    'usageMetadata' => [
                        'promptTokenCount' => 11,
                        'candidatesTokenCount' => 4,
                        'totalTokenCount' => 15,
                    ],
                ]);
            },
        ]);

        $client = new LlmClient(new TokenBudgetGuard($this->inMemoryBudgetStore()));

        // Ollama
        config()->set('triage.llm.driver', 'ollama');
        $this->assertSame('ollama', $client->complete('sys', 'user')->driver);
        $this->assertCount(768, $client->embed('hello')->vector);

        // OpenAI
        config()->set('triage.llm.driver', 'openai');
        config()->set('triage.llm.drivers.openai.api_key', 'test-openai-key');
        $this->assertSame('openai', $client->complete('sys', 'user')->driver);
        $this->assertSame('openai', $client->embed('hello')->driver);

        // Anthropic (chat uses anthropic, embed falls back to ollama)
        config()->set('triage.llm.driver', 'anthropic');
        config()->set('triage.llm.drivers.anthropic.api_key', 'test-anthropic-key');
        $this->assertSame('anthropic', $client->complete('sys', 'user')->driver);
        $this->assertSame('ollama', $client->embed('hello')->driver);

        // Gemini
        config()->set('triage.llm.driver', 'gemini');
        config()->set('triage.llm.drivers.gemini.api_key', 'test-gemini-key');
        $this->assertSame('gemini', $client->complete('sys', 'user')->driver);
        $this->assertSame('gemini', $client->embed('hello')->driver);

        Http::fake([
            'qwen-llm:8080/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => '{"summary":"qwen ok"}']]],
                'usage' => ['total_tokens' => 20],
            ]),
            'embed-llm:8080/v1/embeddings' => Http::response([
                'data' => [['embedding' => $vector]],
                'usage' => ['total_tokens' => 6],
            ]),
            'deepseek-llm:8080/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => '{"summary":"deepseek ok"}']]],
                'usage' => ['total_tokens' => 22],
            ]),
        ]);

        // Qwen (with split embed_base_url)
        config()->set('triage.llm.driver', 'qwen');
        config()->set('triage.llm.drivers.qwen.base_url', 'http://qwen-llm:8080/v1');
        config()->set('triage.llm.drivers.qwen.embed_base_url', 'http://embed-llm:8080/v1');
        config()->set('triage.llm.drivers.qwen.api_key', 'local');
        $this->assertSame('qwen', $client->complete('sys', 'user')->driver);
        $this->assertSame('qwen', $client->embed('hello')->driver);

        // DeepSeek (with split embed_base_url)
        config()->set('triage.llm.driver', 'deepseek');
        config()->set('triage.llm.drivers.deepseek.base_url', 'http://deepseek-llm:8080/v1');
        config()->set('triage.llm.drivers.deepseek.embed_base_url', 'http://embed-llm:8080/v1');
        config()->set('triage.llm.drivers.deepseek.api_key', 'local');
        $this->assertSame('deepseek', $client->complete('sys', 'user')->driver);
        $this->assertSame('deepseek', $client->embed('hello')->driver);
    }

    public function test_unconfigured_driver_reports_not_configured_and_throws(): void
    {
        config()->set('triage.llm.driver', null);
        config()->set('triage.llm.embed_driver', null);

        $client = new LlmClient(new TokenBudgetGuard($this->inMemoryBudgetStore()));
        $this->assertFalse($client->isConfigured());
        $this->assertNull($client->configuredDriver());

        $this->expectException(LlmProviderException::class);
        $client->complete('sys', 'user');
    }

    public function test_budget_guard_blocks_http_call_when_exhausted(): void
    {
        Http::fake();
        config()->set('triage.llm.driver', 'ollama');
        config()->set('triage.budgets.daily_max_tokens', 10);

        $store = $this->inMemoryBudgetStore();
        $store->increment((new TokenBudgetGuard($store))->dailyKey(), 10, 3600);

        $client = new LlmClient(new TokenBudgetGuard($store));

        try {
            $client->complete('sys', 'user');
            $this->fail('Expected TokenBudgetExceededException');
        } catch (TokenBudgetExceededException) {
            Http::assertNothingSent();
        }
    }

    private function inMemoryBudgetStore(): BudgetStore
    {
        return new class implements BudgetStore
        {
            public array $values = [];

            public function get(string $key): int
            {
                return $this->values[$key] ?? 0;
            }

            public function increment(string $key, int $amount, int $ttlSeconds): int
            {
                $this->values[$key] = ($this->values[$key] ?? 0) + $amount;

                return $this->values[$key];
            }
        };
    }
}
