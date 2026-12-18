<?php

namespace Tests\Support;

use App\Models\CommitDiff;
use App\Models\IncidentEpisode;
use App\Models\Postmortem;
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

    /**
     * @var array<string, Postmortem>
     */
    public array $postmortems = [];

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

    public function listEpisodes(
        ?string $status = null,
        ?string $serviceName = null,
        int $limit = 50,
    ): Collection {
        return collect($this->episodes)
            ->filter(static function (IncidentEpisode $ep) use ($status, $serviceName): bool {
                if ($status === 'active') {
                    if (! in_array($ep->status, [
                        IncidentEpisode::STATUS_OPEN,
                        IncidentEpisode::STATUS_TRIAGING,
                        IncidentEpisode::STATUS_MITIGATED,
                    ], true)) {
                        return false;
                    }
                } elseif ($status !== null && $status !== '' && $ep->status !== $status) {
                    return false;
                }

                if ($serviceName !== null && $serviceName !== '' && $ep->service_name !== $serviceName) {
                    return false;
                }

                return true;
            })
            ->sortByDesc(static fn (IncidentEpisode $ep): int => $ep->last_seen_at?->getTimestamp() ?? 0)
            ->take(max(1, min(200, $limit)))
            ->values();
    }

    public function findCommitDiff(string $sha): ?CommitDiff
    {
        return $this->commits[$sha] ?? null;
    }

    public function upsertPostmortemForEpisode(string $episodeId, array $attributes): Postmortem
    {
        $postmortem = $this->findPostmortemForEpisode($episodeId);
        if ($postmortem === null) {
            $postmortem = new Postmortem;
            $postmortem->id = Str::uuid()->toString();
            $postmortem->episode_id = $episodeId;
            $postmortem->created_at = now();
        }

        $postmortem->fill($attributes);
        $this->postmortems[$postmortem->id] = $postmortem;

        return $postmortem;
    }

    public function findPostmortemForEpisode(string $episodeId): ?Postmortem
    {
        foreach ($this->postmortems as $postmortem) {
            if ($postmortem->episode_id === $episodeId) {
                return $postmortem;
            }
        }

        return null;
    }

    public function episodeStats(): array
    {
        $open = 0;
        $triaging = 0;
        $mitigated = 0;
        $resolved = 0;
        $occurrences = 0;
        $tokens = 0;
        $verified = 0;
        $services = [];

        foreach ($this->episodes as $ep) {
            match ($ep->status) {
                IncidentEpisode::STATUS_OPEN => $open++,
                IncidentEpisode::STATUS_TRIAGING => $triaging++,
                IncidentEpisode::STATUS_MITIGATED => $mitigated++,
                IncidentEpisode::STATUS_RESOLVED => $resolved++,
                default => null,
            };

            $occurrences += (int) $ep->occurrence_count;
            $tokens += (int) $ep->tokens_consumed;
            if ((bool) data_get($ep->decodedReport(), 'verification.verified', false)) {
                $verified++;
            }
            $services[$ep->service_name] = true;
        }

        $serviceList = array_keys($services);
        sort($serviceList);

        return [
            'total_episodes' => count($this->episodes),
            'open_count' => $open,
            'triaging_count' => $triaging,
            'mitigated_count' => $mitigated,
            'resolved_count' => $resolved,
            'total_occurrences' => $occurrences,
            'total_tokens_consumed' => $tokens,
            'verified_mitigations' => $verified,
            'services' => $serviceList,
        ];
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
