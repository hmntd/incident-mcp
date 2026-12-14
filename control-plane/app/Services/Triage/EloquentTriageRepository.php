<?php

namespace App\Services\Triage;

use App\Models\CommitDiff;
use App\Models\IncidentEpisode;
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
