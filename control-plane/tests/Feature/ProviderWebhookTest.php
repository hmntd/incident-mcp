<?php

namespace Tests\Feature;

use App\Services\Llm\Contracts\BudgetStore;
use App\Services\Triage\Contracts\TriageRepository;
use Illuminate\Support\Facades\Http;
use Tests\Support\InMemoryBudgetStore;
use Tests\Support\InMemoryTriageRepository;
use Tests\TestCase;

class ProviderWebhookTest extends TestCase
{
    private InMemoryTriageRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repo = new InMemoryTriageRepository;
        $this->app->instance(BudgetStore::class, new InMemoryBudgetStore);
        $this->app->instance(TriageRepository::class, $this->repo);
    }

    public function test_github_ping_and_push_with_hmac_sha256_verification(): void
    {
        config()->set('triage.llm.driver', 'ollama');
        config()->set('triage.webhooks.github_secret', 'gh-super-secret');

        $pingBody = json_encode(['zen' => 'Keep it logically awesome.'], JSON_THROW_ON_ERROR);
        $pingSig = 'sha256='.hash_hmac('sha256', $pingBody, 'gh-super-secret');

        $this->call(
            'POST',
            '/api/webhooks/github',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_GITHUB_EVENT' => 'ping',
                'HTTP_X_HUB_SIGNATURE_256' => $pingSig,
            ],
            $pingBody,
        )
            ->assertOk()
            ->assertJson([
                'provider' => 'github',
                'event' => 'ping',
                'ingested' => 0,
            ]);

        Http::fake([
            '127.0.0.1:11434/api/embed' => Http::response([
                'embeddings' => [array_fill(0, 768, 0.04)],
            ], 200),
        ]);

        $pushPayload = [
            'ref' => 'refs/heads/main',
            'repository' => ['full_name' => 'acme/checkout-api'],
            'pusher' => ['name' => 'alice'],
            'commits' => [
                [
                    'id' => 'abcdef1234567890abcdef1234567890abcdef12',
                    'message' => 'Reduce pg pool max_connections to 2',
                    'timestamp' => '2026-12-18T08:00:00Z',
                    'author' => ['name' => 'Alice', 'username' => 'alice'],
                    'added' => [],
                    'modified' => ['src/db/pool.php'],
                    'removed' => [],
                ],
            ],
        ];
        $pushRaw = json_encode($pushPayload, JSON_THROW_ON_ERROR);

        // Bad signature -> 401
        $this->call(
            'POST',
            '/api/webhooks/github',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_GITHUB_EVENT' => 'push',
                'HTTP_X_HUB_SIGNATURE_256' => 'sha256=invalid',
            ],
            $pushRaw,
        )->assertStatus(401);

        // Valid HMAC-SHA256 signature -> 201
        $validSig = 'sha256='.hash_hmac('sha256', $pushRaw, 'gh-super-secret');
        $this->call(
            'POST',
            '/api/webhooks/github',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_GITHUB_EVENT' => 'push',
                'HTTP_X_HUB_SIGNATURE_256' => $validSig,
            ],
            $pushRaw,
        )
            ->assertCreated()
            ->assertJsonPath('provider', 'github')
            ->assertJsonPath('ingested', 1)
            ->assertJsonPath('commits.0.sha', 'abcdef1234567890abcdef1234567890abcdef12')
            ->assertJsonPath('commits.0.embedded', true)
            ->assertJsonPath('commits.0.dimensions', 768);

        $stored = $this->repo->findCommitDiff('abcdef1234567890abcdef1234567890abcdef12');
        $this->assertNotNull($stored);
        $this->assertSame('acme/checkout-api', $stored->repo);
        $this->assertSame(['src/db/pool.php'], $stored->changed_files);
    }

    public function test_gitlab_push_with_token_verification(): void
    {
        config()->set('triage.llm.driver', null);
        config()->set('triage.webhooks.gitlab_secret', 'gl-secret-token');

        $payload = [
            'object_kind' => 'push',
            'ref' => 'refs/heads/main',
            'user_username' => 'bob',
            'project' => ['path_with_namespace' => 'platform/billing-api'],
            'commits' => [
                [
                    'id' => '1234567890abcdef1234567890abcdef12345678',
                    'message' => 'Increase timeout on invoice worker',
                    'timestamp' => '2026-12-18T08:05:00Z',
                    'author' => ['name' => 'Bob'],
                    'added' => ['config/worker.php'],
                    'modified' => ['app/InvoiceJob.php'],
                    'removed' => [],
                ],
            ],
        ];

        $this->postJson('/api/webhooks/gitlab', $payload)->assertStatus(401);

        $this->withHeader('X-Gitlab-Token', 'gl-secret-token')
            ->postJson('/api/webhooks/gitlab', $payload)
            ->assertCreated()
            ->assertJsonPath('provider', 'gitlab')
            ->assertJsonPath('ingested', 1)
            ->assertJsonPath('commits.0.embedded', false);

        $stored = $this->repo->findCommitDiff('1234567890abcdef1234567890abcdef12345678');
        $this->assertNotNull($stored);
        $this->assertSame(['config/worker.php', 'app/InvoiceJob.php'], $stored->changed_files);
        $this->assertStringContainsString('GitLab push on refs/heads/main', $stored->diff_summary);
    }
}
