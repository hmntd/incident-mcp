<?php

namespace Tests\Feature;

use App\Jobs\SendIncidentNotificationJob;
use App\Jobs\TriageIncidentJob;
use App\Models\IncidentEpisode;
use App\Services\Llm\Contracts\BudgetStore;
use App\Services\Llm\LlmClient;
use App\Services\Triage\Contracts\TriageRepository;
use App\Services\Triage\HybridSearchService;
use App\Services\Triage\SandboxVerifier;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\InMemoryBudgetStore;
use Tests\Support\InMemoryTriageRepository;
use Tests\TestCase;

class TriageIncidentJobTest extends TestCase
{
    private string $repoDir;

    private InMemoryTriageRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repo = new InMemoryTriageRepository;
        $this->app->instance(BudgetStore::class, new InMemoryBudgetStore);
        $this->app->instance(TriageRepository::class, $this->repo);

        $this->repoDir = sys_get_temp_dir().'/incident-mcp-job-repo-'.Str::uuid()->toString();
        File::ensureDirectoryExists($this->repoDir);
        file_put_contents($this->repoDir.'/pool.php', "<?php\nfunction pool_max(): int {\n    return 2;\n}\n");
        file_put_contents($this->repoDir.'/pool_test.php', "<?php\nrequire __DIR__ . '/pool.php';\nexit(pool_max() >= 20 ? 0 : 1);\n");

        config()->set('triage.llm.driver', 'ollama');
        config()->set('triage.sandbox.repo_path', $this->repoDir);
        config()->set('triage.sandbox.test_cmd', 'php pool_test.php');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->repoDir);
        parent::tearDown();
    }

    public function test_triage_job_generates_report_verifies_patch_and_marks_mitigated(): void
    {
        [$episode] = $this->repo->upsertActiveEpisode(
            serviceName: 'checkout-api',
            fingerprint: 'feedface12345678',
            severity: 'ERROR',
            message: 'DB connection pool exhausted',
            reportedCount: 12,
        );

        $this->repo->seedTelemetry([
            'time' => now(),
            'trace_id' => '0123456789abcdef0123456789abcdef',
            'span_id' => '0123456789abcdef',
            'service_name' => 'checkout-api',
            'severity' => 'ERROR',
            'fingerprint' => 'feedface12345678',
            'message' => 'DB connection pool exhausted',
            'stack_trace' => 'at pool_max (/app/pool.php:3)',
            'duration_ms' => null,
            'attributes' => [],
        ]);

        $this->repo->upsertCommitDiff('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', [
            'repo' => 'acme/checkout-api',
            'author' => 'alice',
            'message' => 'Lower pool_max to 2',
            'changed_files' => ['pool.php'],
            'diff_summary' => '- return 20;\n+ return 2;',
            'committed_at' => now()->subMinutes(10),
        ]);

        $stubSearch = new class extends HybridSearchService
        {
            public function searchAll(
                string $queryText,
                ?array $queryEmbedding,
                ?string $serviceName = null,
                int $limit = 5,
            ): array {
                return [
                    'postmortems' => [[
                        'id' => 'pm-1',
                        'title' => 'Connection pool exhaustion',
                        'symptoms' => 'Timeout waiting for DB connection',
                        'root_cause' => 'Pool max lowered below concurrency',
                        'resolution' => 'Restore pool_max to 20',
                        'rrf_score' => 0.032,
                    ]],
                    'commits' => [[
                        'sha' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
                        'repo' => 'acme/checkout-api',
                        'message' => 'Lower pool_max to 2',
                        'rrf_score' => 0.031,
                    ]],
                ];
            }
        };

        $patch = <<<'DIFF'
--- a/pool.php
+++ b/pool.php
@@ -1,4 +1,4 @@
 <?php
 function pool_max(): int {
-    return 2;
+    return 20;
 }
DIFF;

        Http::fake([
            '127.0.0.1:11434/api/embed' => Http::response([
                'embeddings' => [array_fill(0, 768, 0.05)],
                'prompt_eval_count' => 10,
            ]),
            '127.0.0.1:11434/api/chat' => Http::response([
                'message' => [
                    'content' => json_encode([
                        'summary' => 'Pool exhaustion caused by commit reducing pool_max to 2.',
                        'root_cause' => 'pool.php returns 2 instead of 20.',
                        'confidence' => 0.95,
                        'suspected_commit' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
                        'remediation_steps' => ['Restore pool_max to 20'],
                        'suggested_patch' => $patch,
                    ]),
                ],
                'prompt_eval_count' => 250,
                'eval_count' => 90,
            ]),
        ]);

        Queue::fake();
        config()->set('triage.notifications.discord_webhook_url', 'https://discord.test/api/webhooks/123');

        $job = new TriageIncidentJob($episode->id);
        $job->handle(
            $this->repo,
            $this->app->make(LlmClient::class),
            $stubSearch,
            $this->app->make(SandboxVerifier::class),
        );

        $updated = $this->repo->findEpisode($episode->id);
        $this->assertNotNull($updated);
        $this->assertSame(IncidentEpisode::STATUS_MITIGATED, $updated->status);
        $this->assertSame('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', $updated->suspected_commit);
        $this->assertSame(350, $updated->tokens_consumed);

        $report = $updated->decodedReport();
        $this->assertIsArray($report);
        $this->assertTrue($report['verification']['verified']);
        $this->assertSame('verified', $report['verification']['status']);
        $this->assertNotEmpty($report['matched_postmortems']);
        $this->assertNotEmpty($report['matched_commits']);

        Queue::assertPushedOn(
            'triage',
            SendIncidentNotificationJob::class,
            static fn (SendIncidentNotificationJob $job): bool => ($job->notificationPayload['episode_id'] ?? null) === $episode->id
                && ($job->notificationPayload['event_type'] ?? null) === 'patch.verified'
                && ($job->notificationPayload['patch_verified'] ?? false) === true,
        );
    }
}
