<?php

namespace App\Services\Triage;

use App\Models\CommitDiff;
use App\Models\IncidentEpisode;
use App\Models\Postmortem;
use App\Models\TelemetryEvent;
use App\Services\Triage\Contracts\TriageRepository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EloquentTriageRepository implements TriageRepository
{
    public function upsertActiveEpisode(
        string $serviceName,
        string $fingerprint,
        string $severity,
        string $message,
        int $reportedCount,
    ): array {
        try {
            return DB::transaction(fn (): array => $this->performUpsert(
                $serviceName,
                $fingerprint,
                $severity,
                $message,
                $reportedCount,
            ));
        } catch (QueryException) {
            return DB::transaction(fn (): array => $this->performUpsert(
                $serviceName,
                $fingerprint,
                $severity,
                $message,
                $reportedCount,
            ));
        }
    }

    public function findEpisode(string $episodeId): ?IncidentEpisode
    {
        if (! Str::isUuid($episodeId)) {
            return null;
        }

        return IncidentEpisode::find($episodeId);
    }

    public function saveEpisode(IncidentEpisode $episode): void
    {
        $episode->save();
    }

    public function incrementEpisodeTokens(string $episodeId, int $tokens): void
    {
        IncidentEpisode::whereKey($episodeId)->increment('tokens_consumed', $tokens);
    }

    public function upsertCommitDiff(string $sha, array $attributes): CommitDiff
    {
        return CommitDiff::updateOrCreate(['sha' => $sha], $attributes);
    }

    public function recentTelemetryForEpisode(
        string $serviceName,
        string $fingerprint,
        int $limit = 10,
    ): Collection {
        return TelemetryEvent::query()
            ->where('service_name', $serviceName)
            ->where('fingerprint', $fingerprint)
            ->orderByDesc('time')
            ->limit($limit)
            ->get();
    }

    public function recentCommits(int $limit = 10): Collection
    {
        return CommitDiff::query()
            ->orderByDesc('committed_at')
            ->limit($limit)
            ->get();
    }

    public function listEpisodes(
        ?string $status = null,
        ?string $serviceName = null,
        int $limit = 50,
    ): Collection {
        $query = IncidentEpisode::query();

        if ($status === 'active') {
            $query->whereIn('status', [
                IncidentEpisode::STATUS_OPEN,
                IncidentEpisode::STATUS_TRIAGING,
                IncidentEpisode::STATUS_MITIGATED,
            ]);
        } elseif ($status !== null && $status !== '') {
            $query->where('status', $status);
        }

        if ($serviceName !== null && $serviceName !== '') {
            $query->where('service_name', $serviceName);
        }

        return $query
            ->orderByDesc('last_seen_at')
            ->limit(max(1, min(200, $limit)))
            ->get();
    }

    public function findCommitDiff(string $sha): ?CommitDiff
    {
        return CommitDiff::find($sha);
    }

    public function upsertPostmortemForEpisode(string $episodeId, array $attributes): Postmortem
    {
        return Postmortem::updateOrCreate(['episode_id' => $episodeId], $attributes);
    }

    public function findPostmortemForEpisode(string $episodeId): ?Postmortem
    {
        if (! Str::isUuid($episodeId)) {
            return null;
        }

        return Postmortem::query()->where('episode_id', $episodeId)->first();
    }

    public function episodeStats(): array
    {
        $episodes = IncidentEpisode::query()->get([
            'service_name',
            'status',
            'occurrence_count',
            'tokens_consumed',
            'root_cause_report',
        ]);

        return $this->computeStatsFromCollection($episodes);
    }

    /**
     * @param  Collection<int, IncidentEpisode>  $episodes
     * @return array<string, mixed>
     */
    private function computeStatsFromCollection(Collection $episodes): array
    {
        $open = 0;
        $triaging = 0;
        $mitigated = 0;
        $resolved = 0;
        $occurrences = 0;
        $tokens = 0;
        $verified = 0;
        $services = [];

        foreach ($episodes as $ep) {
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
            'total_episodes' => $episodes->count(),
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

    /**
     * @return array{0: IncidentEpisode, 1: bool}
     */
    private function performUpsert(
        string $serviceName,
        string $fingerprint,
        string $severity,
        string $message,
        int $reportedCount,
    ): array {
        $existing = IncidentEpisode::query()
            ->where('service_name', $serviceName)
            ->where('fingerprint', $fingerprint)
            ->whereIn('status', IncidentEpisode::ACTIVE_STATUSES)
            ->lockForUpdate()
            ->first();

        $now = now();

        if ($existing !== null) {
            $existing->occurrence_count = max($existing->occurrence_count + 1, $reportedCount);
            $existing->last_seen_at = $now;
            $existing->save();

            return [$existing, false];
        }

        $titleText = $message !== '' ? $message : 'Anomalous telemetry detected';
        $title = Str::limit("[{$severity}] {$serviceName}: {$titleText}", 255, '');

        $episode = IncidentEpisode::create([
            'service_name' => $serviceName,
            'fingerprint' => $fingerprint,
            'status' => IncidentEpisode::STATUS_OPEN,
            'title' => $title,
            'occurrence_count' => $reportedCount,
            'first_seen_at' => $now,
            'last_seen_at' => $now,
        ]);

        return [$episode, true];
    }
}
