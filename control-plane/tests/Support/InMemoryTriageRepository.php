<?php

namespace Tests\Support;

use App\Models\CommitDiff;
use App\Models\IncidentEpisode;
use App\Models\TelemetryEvent;
use App\Services\Triage\Contracts\TriageRepository;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class InMemoryTriageRepository implements TriageRepository
{
    /**
     * @var array<string, IncidentEpisode>
     */
    public array $episodes = [];

    /**
     * @var array<string, CommitDiff>
     */
    public array $commits = [];

    /**
     * @var array<int, TelemetryEvent>
     */
    public array $telemetry = [];

    public function upsertActiveEpisode(
        string $serviceName,
        string $fingerprint,
        string $severity,
        string $message,
        int $reportedCount,
    ): array {
        $now = now();

        foreach ($this->episodes as $episode) {
            if (
                $episode->service_name === $serviceName
                && $episode->fingerprint === $fingerprint
                && in_array($episode->status, IncidentEpisode::ACTIVE_STATUSES, true)
            ) {
                $episode->occurrence_count = max($episode->occurrence_count + 1, $reportedCount);
                $episode->last_seen_at = $now;

                return [$episode, false];
            }
        }

        $titleText = $message !== '' ? $message : 'Anomalous telemetry detected';
        $episode = new IncidentEpisode([
            'service_name' => $serviceName,
            'fingerprint' => $fingerprint,
            'status' => IncidentEpisode::STATUS_OPEN,
            'title' => Str::limit("[{$severity}] {$serviceName}: {$titleText}", 255, ''),
            'occurrence_count' => $reportedCount,
            'first_seen_at' => $now,
            'last_seen_at' => $now,
            'tokens_consumed' => 0,
        ]);
        $episode->id = Str::uuid()->toString();
        $this->episodes[$episode->id] = $episode;

        return [$episode, true];
    }

    public function findEpisode(string $episodeId): ?IncidentEpisode
    {
        return $this->episodes[$episodeId] ?? null;
    }

    public function saveEpisode(IncidentEpisode $episode): void
    {
        if (! is_string($episode->id) || $episode->id === '') {
            $episode->id = Str::uuid()->toString();
        }
        $this->episodes[$episode->id] = $episode;
    }

    public function incrementEpisodeTokens(string $episodeId, int $tokens): void
    {
        if (isset($this->episodes[$episodeId])) {
            $this->episodes[$episodeId]->tokens_consumed += $tokens;
        }
    }

    public function upsertCommitDiff(string $sha, array $attributes): CommitDiff
    {
        $commit = new CommitDiff(array_merge($attributes, ['sha' => $sha]));
        $this->commits[$sha] = $commit;

        return $commit;
    }

    public function recentTelemetryForEpisode(
        string $serviceName,
        string $fingerprint,
        int $limit = 10,
    ): Collection {
        return collect($this->telemetry)
            ->filter(static fn (TelemetryEvent $event): bool => $event->service_name === $serviceName && $event->fingerprint === $fingerprint)
            ->sortByDesc(static fn (TelemetryEvent $event): int => $event->time?->getTimestamp() ?? 0)
            ->take($limit)
            ->values();
    }

    public function recentCommits(int $limit = 10): Collection
    {
        return collect($this->commits)
            ->sortByDesc(static fn (CommitDiff $commit): int => $commit->committed_at?->getTimestamp() ?? 0)
            ->take($limit)
            ->values();
    }

    public function seedTelemetry(array $attributes): TelemetryEvent
    {
        $event = new TelemetryEvent;
        foreach ($attributes as $key => $value) {
            $event->setAttribute($key, $value);
        }
        $this->telemetry[] = $event;

        return $event;
    }
}
