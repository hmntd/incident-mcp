<?php

namespace Tests\Unit;

use App\Models\IncidentEpisode;
use App\Services\Llm\Exceptions\TokenBudgetExceededException;
use App\Services\Llm\TokenBudgetGuard;
use Tests\Support\InMemoryBudgetStore;
use Tests\Support\InMemoryTriageRepository;
use Tests\TestCase;

class TokenBudgetGuardTest extends TestCase
{
    public function test_enforces_episode_and_daily_budgets_and_records_ttls(): void
    {
        $store = new InMemoryBudgetStore;
        $repo = new InMemoryTriageRepository;

        $episode = new IncidentEpisode([
            'service_name' => 'checkout-api',
            'fingerprint' => 'abc123',
            'status' => IncidentEpisode::STATUS_OPEN,
            'title' => 'Timeout error',
            'occurrence_count' => 1,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'tokens_consumed' => 0,
        ]);
        $repo->saveEpisode($episode);

        $guard = new TokenBudgetGuard($store, $repo);
        $guard->assertWithinBudget($episode->id, 500);
        $guard->recordUsage($episode->id, 1200);

        $episodeKey = $guard->episodeKey($episode->id);
        $dailyKey = $guard->dailyKey();

        $this->assertSame(1200, $store->get($episodeKey));
        $this->assertSame(86400, $store->ttls[$episodeKey]);
        $this->assertSame(1200, $store->get($dailyKey));
        $this->assertSame(172800, $store->ttls[$dailyKey]);
        $this->assertSame(1200, $repo->findEpisode($episode->id)?->tokens_consumed);

        $this->expectException(TokenBudgetExceededException::class);
        $guard->assertWithinBudget($episode->id, 14000);
    }

    public function test_throws_when_daily_budget_is_exhausted(): void
    {
        config()->set('triage.budgets.daily_max_tokens', 1000);

        $store = new InMemoryBudgetStore;
        $guard = new TokenBudgetGuard($store);
        $guard->recordUsage(null, 1000);

        $this->expectException(TokenBudgetExceededException::class);
        $guard->assertWithinBudget(null, 1);
    }
}
