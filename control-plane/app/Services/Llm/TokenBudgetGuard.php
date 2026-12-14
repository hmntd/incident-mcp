<?php

namespace App\Services\Llm;

use App\Services\Llm\Contracts\BudgetStore;
use App\Services\Llm\Exceptions\TokenBudgetExceededException;
use App\Services\Triage\Contracts\TriageRepository;

class TokenBudgetGuard
{
    public function __construct(
        private readonly BudgetStore $store,
        private readonly ?TriageRepository $repository = null,
    ) {}

    public function episodeKey(string $episodeId): string
    {
        return "budget:episode:{$episodeId}";
    }

    public function dailyKey(?string $date = null): string
    {
        $day = $date ?? now()->utc()->format('Y-m-d');

        return "budget:daily:{$day}";
    }

    public function assertWithinBudget(?string $episodeId, int $estimatedTokens = 0): void
    {
        $dailyMax = (int) config('triage.budgets.daily_max_tokens', 250000);
        $dailyKey = $this->dailyKey();
        $dailyUsed = $this->store->get($dailyKey);

        if ($dailyUsed >= $dailyMax || ($estimatedTokens > 0 && ($dailyUsed + $estimatedTokens) > $dailyMax)) {
            throw new TokenBudgetExceededException(
                "Daily token budget exceeded ({$dailyUsed}/{$dailyMax}) for {$dailyKey}."
            );
        }

        if ($episodeId !== null && $episodeId !== '') {
            $episodeMax = (int) config('triage.budgets.episode_max_tokens', 15000);
            $episodeKey = $this->episodeKey($episodeId);
            $episodeUsed = $this->store->get($episodeKey);

            if ($episodeUsed >= $episodeMax || ($estimatedTokens > 0 && ($episodeUsed + $estimatedTokens) > $episodeMax)) {
                throw new TokenBudgetExceededException(
                    "Episode token budget exceeded ({$episodeUsed}/{$episodeMax}) for {$episodeKey}."
                );
            }
        }
    }

    public function recordUsage(?string $episodeId, int $tokens): void
    {
        if ($tokens <= 0) {
            return;
        }

        $dailyTtl = (int) config('triage.budgets.daily_ttl_seconds', 172800);
        $this->store->increment($this->dailyKey(), $tokens, $dailyTtl);

        if ($episodeId !== null && $episodeId !== '') {
            $episodeTtl = (int) config('triage.budgets.episode_ttl_seconds', 86400);
            $this->store->increment($this->episodeKey($episodeId), $tokens, $episodeTtl);

            $this->repository?->incrementEpisodeTokens($episodeId, $tokens);
        }
    }
}
