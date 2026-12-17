<?php

namespace Tests\Feature;

use App\Services\Llm\Contracts\BudgetStore;
use App\Services\Triage\Contracts\TriageRepository;
use Illuminate\Support\Facades\Http;
use Tests\Support\InMemoryBudgetStore;
use Tests\Support\InMemoryTriageRepository;
use Tests\TestCase;

class GitWebhookTest extends TestCase
{
    private InMemoryTriageRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repo = new InMemoryTriageRepository;
        $this->app->instance(BudgetStore::class, new InMemoryBudgetStore);
        $this->app->instance(TriageRepository::class, $this->repo);

        config()->set('triage.llm.driver', 'ollama');
    }

    public function test_stores_commit_diff_with_768_dim_embedding_and_supports_upsert(): void
    {
        $vector = array_fill(0, 768, 0.25);

        Http::fake([
            '127.0.0.1:11434/api/embed' => Http::response([
                'embeddings' => [$vector],
                'prompt_eval_count' => 15,
            ]),
        ]);

        $payload = [
            'sha' => '1111111111111111111111111111111111111111',
            'repo' => 'acme/checkout-api',
            'author' => 'alice',
            'message' => 'Reduce pg pool max connections',
            'changed_files' => ['src/db.ts', 'config/pool.json'],
            'diff_summary' => '- max: 20\n+ max: 2',
            'committed_at' => '2026-12-14T18:00:00Z',
        ];

        $response = $this->postJson('/api/webhooks/git', $payload);
        $response->assertCreated()
            ->assertJson([
                'sha' => $payload['sha'],
                'embedded' => true,
                'dimensions' => 768,
            ]);

        $commit = $this->repo->commits[$payload['sha']];
        $this->assertSame(['src/db.ts', 'config/pool.json'], $commit->changed_files);
        $this->assertCount(768, $commit->embedding);

        // Idempotent upsert with updated message
        $payload['message'] = 'Reduce pg pool max connections (hotfix)';
        $this->postJson('/api/webhooks/git', $payload)->assertCreated();
        $this->assertCount(1, $this->repo->commits);
        $this->assertSame('Reduce pg pool max connections (hotfix)', $this->repo->commits[$payload['sha']]->message);
    }

    public function test_enforces_optional_webhook_secret(): void
    {
        config()->set('triage.webhooks.git_secret', 'top-secret');

        $payload = [
            'sha' => '2222222222222222222222222222222222222222',
            'repo' => 'acme/checkout-api',
            'author' => 'bob',
            'message' => 'test',
            'changed_files' => ['README.md'],
            'diff_summary' => '+ hello',
        ];

        $this->postJson('/api/webhooks/git', $payload)->assertStatus(401);

        Http::fake([
            '127.0.0.1:11434/api/embed' => Http::response([
                'embeddings' => [array_fill(0, 768, 0.1)],
            ]),
        ]);

        $this->withHeader('X-Webhook-Secret', 'top-secret')
            ->postJson('/api/webhooks/git', $payload)
            ->assertCreated();
    }

    public function test_validates_git_webhook_payload(): void
    {
        $this->postJson('/api/webhooks/git', ['sha' => 'only-sha'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['repo', 'author', 'message', 'changed_files', 'diff_summary']);
    }
}
