<?php

namespace App\Services\Triage\Contracts;

use App\Models\CommitDiff;
use App\Models\IncidentEpisode;
use App\Models\Postmortem;
use App\Models\TelemetryEvent;
use Illuminate\Support\Collection;

interface TriageRepository
{
    /**
     * Upsert an active (open/triaging) episode for (service_name, fingerprint).
     *
     * @return array{0: IncidentEpisode, 1: bool} [episode, isNew]
     */
    public function upsertActiveEpisode(
        string $serviceName,
        string $fingerprint,
        string $severity,
        string $message,
        int $reportedCount,
    ): array;

    public function findEpisode(string $episodeId): ?IncidentEpisode;

    public function saveEpisode(IncidentEpisode $episode): void;

    public function incrementEpisodeTokens(string $episodeId, int $tokens): void;

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function upsertCommitDiff(string $sha, array $attributes): CommitDiff;

    /**
     * @return Collection<int, TelemetryEvent>
     */
    public function recentTelemetryForEpisode(
        string $serviceName,
        string $fingerprint,
        int $limit = 10,
    ): Collection;

    /**
     * @return Collection<int, CommitDiff>
     */
    public function recentCommits(int $limit = 10): Collection;

    /**
     * @return Collection<int, IncidentEpisode>
     */
    public function listEpisodes(
        ?string $status = null,
        ?string $serviceName = null,
        int $limit = 50,
    ): Collection;

    public function findCommitDiff(string $sha): ?CommitDiff;

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function upsertPostmortemForEpisode(string $episodeId, array $attributes): Postmortem;

    public function findPostmortemForEpisode(string $episodeId): ?Postmortem;

    /**
     * @return array<string, mixed>
     */
    public function episodeStats(): array;
}
