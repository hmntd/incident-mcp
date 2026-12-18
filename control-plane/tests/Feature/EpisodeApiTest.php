<?php

namespace Tests\Feature;

use App\Jobs\TriageIncidentJob;
use App\Models\IncidentEpisode;
use App\Services\Llm\Contracts\BudgetStore;
use App\Services\Triage\Contracts\TriageRepository;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryBudgetStore;
use Tests\Support\InMemoryTriageRepository;
use Tests\TestCase;

class EpisodeApiTest extends TestCase
{
    private InMemoryTriageRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repo = new InMemoryTriageRepository;
        $this->app->instance(TriageRepository::class, $this->repo);
    }

    public function test_lists_and_filters_episodes_ordered_by_last_seen_at(): void
    {
        $ep1 = new IncidentEpisode([
            'service_name' => 'checkout-api',
            'fingerprint' => 'fp-1',
            'status' => IncidentEpisode::STATUS_OPEN,
            'title' => '[ERROR] checkout-api: pool exhausted',
            'occurrence_count' => 15,
            'first_seen_at' => now()->subMinutes(20),
            'last_seen_at' => now()->subMinutes(10),
            'tokens_consumed' => 200,
        ]);
        $ep1->id = '11111111-1111-1111-1111-111111111111';

        $ep2 = new IncidentEpisode([
            'service_name' => 'billing-api',
            'fingerprint' => 'fp-2',
            'status' => IncidentEpisode::STATUS_MITIGATED,
            'title' => '[FATAL] billing-api: OOM',
            'occurrence_count' => 50,
            'first_seen_at' => now()->subMinutes(15),
            'last_seen_at' => now()->subMinute(),
            'suspected_commit' => 'deadbeef1234567890abcdef1234567890abcdef',
            'root_cause_report' => json_encode([
                'summary' => 'Fixed leak',
                'verification' => ['verified' => true, 'status' => 'verified', 'exit_code' => 0],
            ]),
            'tokens_consumed' => 450,
        ]);
        $ep2->id = '22222222-2222-2222-2222-222222222222';

        $ep3 = new IncidentEpisode([
            'service_name' => 'checkout-api',
            'fingerprint' => 'fp-3',
            'status' => IncidentEpisode::STATUS_RESOLVED,
            'title' => '[ERROR] checkout-api: old timeout',
            'occurrence_count' => 3,
            'first_seen_at' => now()->subHours(2),
            'last_seen_at' => now()->subHour(),
            'tokens_consumed' => 100,
        ]);
        $ep3->id = '33333333-3333-3333-3333-333333333333';

        $this->repo->saveEpisode($ep1);
        $this->repo->saveEpisode($ep2);
        $this->repo->saveEpisode($ep3);

        // Ordered by last_seen_at DESC
        $all = $this->getJson('/api/episodes')->assertOk();
        $this->assertSame(
            [$ep2->id, $ep1->id, $ep3->id],
            array_column($all->json('episodes'), 'id'),
        );
        $this->assertTrue($all->json('episodes.0.patch_verified'));
        $this->assertTrue($all->json('episodes.0.has_report'));

        // status=active includes open, triaging, mitigated (excludes resolved)
        $active = $this->getJson('/api/episodes?status=active')->assertOk();
        $this->assertSame([$ep2->id, $ep1->id], array_column($active->json('episodes'), 'id'));

        // service_name + status filter
        $filtered = $this->getJson('/api/episodes?service_name=checkout-api&status=open')->assertOk();
        $this->assertSame([$ep1->id], array_column($filtered->json('episodes'), 'id'));
    }

    public function test_shows_episode_detail_and_returns_404_when_missing(): void
    {
        $sha = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $this->repo->upsertCommitDiff($sha, [
            'repo' => 'acme/checkout-api',
            'author' => 'alice',
            'message' => 'Lower pg pool max',
            'changed_files' => ['src/db.ts'],
            'diff_summary' => "- max: 20\n+ max: 2",
            'committed_at' => now()->subMinutes(5),
        ]);

        $episode = new IncidentEpisode([
            'service_name' => 'checkout-api',
            'fingerprint' => 'fp-detail',
            'status' => IncidentEpisode::STATUS_MITIGATED,
            'title' => '[ERROR] checkout-api: pool exhausted',
            'occurrence_count' => 10,
            'first_seen_at' => now()->subMinutes(10),
            'last_seen_at' => now(),
            'suspected_commit' => $sha,
            'root_cause_report' => json_encode([
                'summary' => 'Pool max lowered',
                'root_cause' => 'Commit lowered pool size to 2',
                'confidence' => 0.92,
                'remediation_steps' => ['Restore max: 20'],
                'suggested_patch' => "--- a/src/db.ts\n+++ b/src/db.ts\n@@ -1 +1 @@\n-max: 2\n+max: 20",
                'verification' => ['verified' => true, 'status' => 'verified', 'exit_code' => 0, 'output' => 'ok', 'command' => 'npm test'],
                'matched_postmortems' => [['id' => 'pm-1', 'title' => 'Prior pool outage', 'symptoms' => 'timeouts', 'root_cause' => 'small pool', 'resolution' => 'increase pool', 'rrf_score' => 0.0328]],
            ]),
            'tokens_consumed' => 350,
        ]);
        $episode->id = '44444444-4444-4444-4444-444444444444';
        $this->repo->saveEpisode($episode);

        $this->repo->seedTelemetry([
            'time' => now(),
            'trace_id' => '0123456789abcdef0123456789abcdef',
            'span_id' => '0123456789abcdef',
            'service_name' => 'checkout-api',
            'severity' => 'ERROR',
            'fingerprint' => 'fp-detail',
            'message' => 'pool exhausted',
            'stack_trace' => 'at Pool.acquire (/app/db.ts:42)',
            'duration_ms' => null,
            'attributes' => [],
        ]);

        $res = $this->getJson("/api/episodes/{$episode->id}")->assertOk();
        $res->assertJsonPath('episode.id', $episode->id)
            ->assertJsonPath('episode.report.summary', 'Pool max lowered')
            ->assertJsonPath('episode.report.verification.verified', true)
            ->assertJsonPath('suspected_commit_diff.sha', $sha)
            ->assertJsonPath('suspected_commit_diff.changed_files.0', 'src/db.ts')
            ->assertJsonPath('telemetry.0.message', 'pool exhausted');

        $this->getJson('/api/episodes/99999999-9999-9999-9999-999999999999')->assertStatus(404);
    }

    public function test_resolves_episode_and_handles_missing_id(): void
    {
        $episode = new IncidentEpisode([
            'service_name' => 'checkout-api',
            'fingerprint' => 'fp-resolve',
            'status' => IncidentEpisode::STATUS_MITIGATED,
            'title' => '[ERROR] checkout-api: pool exhausted',
            'occurrence_count' => 7,
            'first_seen_at' => now()->subMinutes(5),
            'last_seen_at' => now(),
            'tokens_consumed' => 120,
        ]);
        $episode->id = '55555555-5555-5555-5555-555555555555';
        $this->repo->saveEpisode($episode);

        $this->postJson("/api/episodes/{$episode->id}/resolve", [
            'mitigation_pr_url' => 'https://github.com/acme/checkout-api/pull/42',
        ])
            ->assertOk()
            ->assertJsonPath('episode.status', 'resolved')
            ->assertJsonPath('episode.mitigation_pr_url', 'https://github.com/acme/checkout-api/pull/42');

        $this->assertSame('resolved', $this->repo->findEpisode($episode->id)?->status);

        $this->postJson('/api/episodes/99999999-9999-9999-9999-999999999999/resolve')
            ->assertStatus(404);
    }

    public function test_stats_and_spa_shell_routes_work(): void
    {
        $ep1 = new IncidentEpisode([
            'service_name' => 'payments-api',
            'fingerprint' => 'fp-s1',
            'status' => IncidentEpisode::STATUS_OPEN,
            'title' => 'Err 1',
            'occurrence_count' => 4,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'tokens_consumed' => 100,
        ]);
        $ep1->id = '66666666-6666-6666-6666-666666666666';

        $ep2 = new IncidentEpisode([
            'service_name' => 'auth-api',
            'fingerprint' => 'fp-s2',
            'status' => IncidentEpisode::STATUS_MITIGATED,
            'title' => 'Err 2',
            'occurrence_count' => 11,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'root_cause_report' => json_encode(['verification' => ['verified' => true]]),
            'tokens_consumed' => 250,
        ]);
        $ep2->id = '77777777-7777-7777-7777-777777777777';

        $this->repo->saveEpisode($ep1);
        $this->repo->saveEpisode($ep2);

        config()->set('triage.llm.driver', null);

        $this->getJson('/api/stats')
            ->assertOk()
            ->assertJson([
                'total_episodes' => 2,
                'open_count' => 1,
                'triaging_count' => 0,
                'mitigated_count' => 1,
                'resolved_count' => 0,
                'total_occurrences' => 15,
                'total_tokens_consumed' => 350,
                'verified_mitigations' => 1,
                'services' => ['auth-api', 'payments-api'],
                'episode_token_budget' => 15000,
                'daily_token_budget' => 250000,
                'llm_driver' => null,
                'llm_configured' => false,
                'notification_channels' => [],
            ]);

        config()->set('triage.llm.driver', 'qwen');
        $this->getJson('/api/stats')
            ->assertOk()
            ->assertJson([
                'llm_driver' => 'qwen',
                'llm_configured' => true,
            ]);

        $this->withoutVite();
        $this->get('/')->assertOk()->assertSee('<div id="app"></div>', false);
        $this->get('/episodes/11111111-1111-1111-1111-111111111111')
            ->assertOk()
            ->assertSee('<div id="app"></div>', false);
    }

    public function test_validates_query_parameters_on_episode_listing(): void
    {
        $this->getJson('/api/episodes?status=bogus')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->getJson('/api/episodes?limit=999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['limit']);
    }

    public function test_resolves_and_saves_embedded_postmortem(): void
    {
        $this->app->instance(BudgetStore::class, new InMemoryBudgetStore);
        config()->set('triage.llm.driver', 'ollama');
        config()->set('triage.llm.drivers.ollama.base_url', 'http://ollama.test:11434');

        $vector = array_fill(0, 768, 0.025);
        Http::fake([
            'http://ollama.test:11434/api/embed' => Http::response([
                'embeddings' => [$vector],
            ], 200),
        ]);

        $episode = new IncidentEpisode([
            'service_name' => 'checkout-api',
            'fingerprint' => 'fp-pm-embed',
            'status' => IncidentEpisode::STATUS_MITIGATED,
            'title' => '[ERROR] checkout-api: pool exhausted',
            'occurrence_count' => 12,
            'first_seen_at' => now()->subMinutes(10),
            'last_seen_at' => now(),
            'tokens_consumed' => 100,
        ]);
        $episode->id = '88888888-8888-4888-8888-888888888888';
        $this->repo->saveEpisode($episode);

        $res = $this->postJson("/api/episodes/{$episode->id}/resolve", [
            'mitigation_pr_url' => 'https://github.com/acme/checkout-api/pull/77',
            'save_as_postmortem' => true,
            'postmortem' => [
                'title' => 'Checkout PG Pool Exhaustion',
                'symptoms' => 'PoolAcquireTimeoutError at pool.php:4',
                'root_cause' => 'Pool max_connections dropped from 20 to 2.',
                'resolution' => 'Restored max_connections to 20.',
            ],
        ])
            ->assertOk()
            ->assertJsonPath('episode.status', 'resolved')
            ->assertJsonPath('postmortem_embedded', true)
            ->assertJsonPath('embedding_warning', null)
            ->assertJsonPath('postmortem.title', 'Checkout PG Pool Exhaustion')
            ->assertJsonPath('postmortem.embedded', true);

        $pmId = $res->json('postmortem.id');
        $this->assertNotNull($pmId);
        $this->assertNotNull($this->repo->findPostmortemForEpisode($episode->id));

        $this->getJson("/api/episodes/{$episode->id}")
            ->assertOk()
            ->assertJsonPath('saved_postmortem.id', $pmId)
            ->assertJsonPath('saved_postmortem.embedded', true);
    }

    public function test_resolves_and_saves_postmortem_with_fts_fallback_when_no_llm_configured(): void
    {
        $this->app->instance(BudgetStore::class, new InMemoryBudgetStore);
        config()->set('triage.llm.driver', null);
        config()->set('triage.llm.embed_driver', null);

        $episode = new IncidentEpisode([
            'service_name' => 'billing-api',
            'fingerprint' => 'fp-pm-fts',
            'status' => IncidentEpisode::STATUS_OPEN,
            'title' => '[ERROR] billing-api: invoice timeout',
            'occurrence_count' => 4,
            'first_seen_at' => now()->subMinutes(5),
            'last_seen_at' => now(),
            'tokens_consumed' => 0,
        ]);
        $episode->id = '99999999-9999-4999-8999-999999999991';
        $this->repo->saveEpisode($episode);

        $this->postJson("/api/episodes/{$episode->id}/resolve", [
            'save_as_postmortem' => true,
            'postmortem' => [
                'title' => 'Billing Invoice Lock Contention',
                'symptoms' => 'Timeout acquiring row lock on invoices table',
                'root_cause' => 'Long-running reporting transaction held locks',
                'resolution' => 'Moved report query to read replica',
            ],
        ])
            ->assertOk()
            ->assertJsonPath('episode.status', 'resolved')
            ->assertJsonPath('postmortem_embedded', false)
            ->assertJsonPath('postmortem.embedded', false);

        $this->assertNotEmpty($this->repo->findPostmortemForEpisode($episode->id));

        $this->postJson("/api/episodes/{$episode->id}/resolve", [
            'save_as_postmortem' => true,
            'postmortem' => [
                'title' => '',
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'postmortem.title',
                'postmortem.symptoms',
                'postmortem.root_cause',
                'postmortem.resolution',
            ]);
    }

    public function test_triggers_manual_retriage_and_enforces_state_guards(): void
    {
        Queue::fake();

        $episode = new IncidentEpisode([
            'service_name' => 'checkout-api',
            'fingerprint' => 'fp-retriage',
            'status' => IncidentEpisode::STATUS_OPEN,
            'title' => '[ERROR] checkout-api: pool exhausted',
            'occurrence_count' => 6,
            'first_seen_at' => now()->subMinutes(5),
            'last_seen_at' => now(),
            'tokens_consumed' => 0,
        ]);
        $episode->id = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1';
        $this->repo->saveEpisode($episode);

        // Missing episode -> 404
        $this->postJson('/api/episodes/bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb/triage')
            ->assertStatus(404);

        // No LLM configured -> 422
        config()->set('triage.llm.driver', null);
        $this->postJson("/api/episodes/{$episode->id}/triage")
            ->assertUnprocessable();
        Queue::assertNothingPushed();

        // LLM configured -> 202 Accepted and job dispatched
        config()->set('triage.llm.driver', 'qwen');
        $this->postJson("/api/episodes/{$episode->id}/triage")
            ->assertStatus(202)
            ->assertJsonPath('queued', true)
            ->assertJsonPath('llm_driver', 'qwen')
            ->assertJsonPath('episode.status', 'triaging');

        Queue::assertPushed(
            TriageIncidentJob::class,
            static fn (TriageIncidentJob $job): bool => $job->episodeId === $episode->id,
        );

        // Already triaging -> 409 Conflict
        $this->postJson("/api/episodes/{$episode->id}/triage")
            ->assertStatus(409);

        // Resolved -> 409 Conflict
        $episode->status = IncidentEpisode::STATUS_RESOLVED;
        $this->repo->saveEpisode($episode);
        $this->postJson("/api/episodes/{$episode->id}/triage")
            ->assertStatus(409);
    }
}
