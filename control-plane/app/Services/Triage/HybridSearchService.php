<?php

namespace App\Services\Triage;

use App\Models\CommitDiff;
use App\Models\Postmortem;
use Illuminate\Support\Facades\DB;

class HybridSearchService
{
    /**
     * Pure Reciprocal Rank Fusion over ranked vector and full-text result lists.
     *
     * @param  array<int, array<string, mixed>>  $vectorResults
     * @param  array<int, array<string, mixed>>  $ftsResults
     * @return array<int, array<string, mixed>>
     */
    public function fuseReciprocalRank(
        array $vectorResults,
        array $ftsResults,
        int $limit = 5,
        int $k = 60,
        string $keyField = 'id',
    ): array {
        $fused = [];

        foreach (array_values($vectorResults) as $idx => $item) {
            $id = (string) ($item[$keyField] ?? '');
            if ($id === '') {
                continue;
            }
            $rank = $idx + 1;
            $fused[$id] = $item;
            $fused[$id]['vector_rank'] = $rank;
            $fused[$id]['fts_rank'] = $fused[$id]['fts_rank'] ?? null;
            $fused[$id]['rrf_score'] = ($fused[$id]['rrf_score'] ?? 0.0) + (1.0 / ($k + $rank));
        }

        foreach (array_values($ftsResults) as $idx => $item) {
            $id = (string) ($item[$keyField] ?? '');
            if ($id === '') {
                continue;
            }
            $rank = $idx + 1;
            if (! isset($fused[$id])) {
                $fused[$id] = $item;
                $fused[$id]['vector_rank'] = null;
                $fused[$id]['rrf_score'] = 0.0;
            }
            $fused[$id]['fts_rank'] = $rank;
            $fused[$id]['rrf_score'] += 1.0 / ($k + $rank);
        }

        $results = array_values($fused);
        usort($results, static function (array $a, array $b): int {
            $cmp = ($b['rrf_score'] <=> $a['rrf_score']);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp((string) ($a['vector_rank'] ?? '999999'), (string) ($b['vector_rank'] ?? '999999'));
        });

        return array_slice($results, 0, max(1, $limit));
    }

    /**
     * @param  array<int, float>|null  $queryEmbedding
     * @return array<int, array<string, mixed>>
     */
    public function searchPostmortems(string $queryText, ?array $queryEmbedding, int $limit = 5): array
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return $this->fallbackPostmortems($queryText, $limit);
        }

        $candidateLimit = max($limit * 4, 20);
        $vectorResults = [];
        $ftsResults = [];

        if (is_array($queryEmbedding) && $queryEmbedding !== []) {
            $vectorLiteral = $this->formatVector($queryEmbedding);
            $rows = DB::select(
                'SELECT id, service_name, title, symptoms, root_cause, resolution, created_at,
                        1.0 - (embedding <=> ?::vector) AS similarity
                 FROM postmortems
                 WHERE embedding IS NOT NULL
                 ORDER BY embedding <=> ?::vector ASC
                 LIMIT ?',
                [$vectorLiteral, $vectorLiteral, $candidateLimit],
            );

            foreach ($rows as $row) {
                $vectorResults[] = [
                    'id' => (string) $row->id,
                    'service_name' => (string) $row->service_name,
                    'title' => (string) $row->title,
                    'symptoms' => (string) $row->symptoms,
                    'root_cause' => (string) $row->root_cause,
                    'resolution' => (string) $row->resolution,
                    'created_at' => (string) $row->created_at,
                    'similarity' => (float) $row->similarity,
                ];
            }
        }

        if (trim($queryText) !== '') {
            $rows = DB::select(
                "SELECT id, service_name, title, symptoms, root_cause, resolution, created_at,
                        ts_rank(search_vector, plainto_tsquery('english', ?))::double precision AS ts_rank
                 FROM postmortems
                 WHERE search_vector @@ plainto_tsquery('english', ?)
                 ORDER BY ts_rank DESC, created_at DESC
                 LIMIT ?",
                [$queryText, $queryText, $candidateLimit],
            );

            foreach ($rows as $row) {
                $ftsResults[] = [
                    'id' => (string) $row->id,
                    'service_name' => (string) $row->service_name,
                    'title' => (string) $row->title,
                    'symptoms' => (string) $row->symptoms,
                    'root_cause' => (string) $row->root_cause,
                    'resolution' => (string) $row->resolution,
                    'created_at' => (string) $row->created_at,
                    'ts_rank' => (float) $row->ts_rank,
                ];
            }
        }

        return $this->fuseReciprocalRank($vectorResults, $ftsResults, $limit, 60, 'id');
    }

    /**
     * @param  array<int, float>|null  $queryEmbedding
     * @return array<int, array<string, mixed>>
     */
    public function searchCommitDiffs(
        string $queryText,
        ?array $queryEmbedding,
        ?string $serviceName = null,
        int $sinceMinutes = 1440,
        int $limit = 5,
    ): array {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return $this->fallbackCommitDiffs($queryText, $serviceName, $sinceMinutes, $limit);
        }

        $candidateLimit = max($limit * 4, 20);
        $cutoff = now()->subMinutes(max(1, $sinceMinutes))->toIso8601String();
        $vectorResults = [];
        $ftsResults = [];

        if (is_array($queryEmbedding) && $queryEmbedding !== []) {
            $vectorLiteral = $this->formatVector($queryEmbedding);
            $rows = DB::select(
                'SELECT sha, repo, author, message, changed_files, diff_summary, committed_at,
                        1.0 - (embedding <=> ?::vector) AS similarity
                 FROM commit_diffs
                 WHERE embedding IS NOT NULL
                   AND committed_at >= ?::timestamptz
                   AND (?::text IS NULL OR repo ILIKE ? OR message ILIKE ? OR diff_summary ILIKE ?)
                 ORDER BY embedding <=> ?::vector ASC
                 LIMIT ?',
                [
                    $vectorLiteral,
                    $cutoff,
                    $serviceName,
                    "%{$serviceName}%",
                    "%{$serviceName}%",
                    "%{$serviceName}%",
                    $vectorLiteral,
                    $candidateLimit,
                ],
            );

            foreach ($rows as $row) {
                $vectorResults[] = $this->normalizeCommitRow($row, ['similarity' => (float) $row->similarity]);
            }
        }

        if (trim($queryText) !== '') {
            $rows = DB::select(
                "SELECT sha, repo, author, message, changed_files, diff_summary, committed_at,
                        ts_rank(search_vector, plainto_tsquery('english', ?))::double precision AS ts_rank
                 FROM commit_diffs
                 WHERE search_vector @@ plainto_tsquery('english', ?)
                   AND committed_at >= ?::timestamptz
                   AND (?::text IS NULL OR repo ILIKE ? OR message ILIKE ? OR diff_summary ILIKE ?)
                 ORDER BY ts_rank DESC, committed_at DESC
                 LIMIT ?",
                [
                    $queryText,
                    $queryText,
                    $cutoff,
                    $serviceName,
                    "%{$serviceName}%",
                    "%{$serviceName}%",
                    "%{$serviceName}%",
                    $candidateLimit,
                ],
            );

            foreach ($rows as $row) {
                $ftsResults[] = $this->normalizeCommitRow($row, ['ts_rank' => (float) $row->ts_rank]);
            }
        }

        return $this->fuseReciprocalRank($vectorResults, $ftsResults, $limit, 60, 'sha');
    }

    /**
     * @param  array<int, float>|null  $queryEmbedding
     * @return array{postmortems: array<int, array<string, mixed>>, commits: array<int, array<string, mixed>>}
     */
    public function searchAll(
        string $queryText,
        ?array $queryEmbedding,
        ?string $serviceName = null,
        int $limit = 5,
    ): array {
        return [
            'postmortems' => $this->searchPostmortems($queryText, $queryEmbedding, $limit),
            'commits' => $this->searchCommitDiffs($queryText, $queryEmbedding, $serviceName, 1440, $limit),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fallbackPostmortems(string $queryText, int $limit): array
    {
        $terms = array_values(array_filter(preg_split('/\s+/', trim($queryText)) ?: []));
        $query = Postmortem::query();

        if ($terms !== []) {
            $query->where(function ($q) use ($terms): void {
                foreach ($terms as $term) {
                    $like = "%{$term}%";
                    $q->orWhere('title', 'like', $like)
                        ->orWhere('symptoms', 'like', $like)
                        ->orWhere('root_cause', 'like', $like);
                }
            });
        }

        return $query->orderByDesc('created_at')
            ->limit($limit)
            ->get()
            ->values()
            ->map(static fn (Postmortem $pm, int $idx): array => [
                'id' => $pm->id,
                'service_name' => $pm->service_name,
                'title' => $pm->title,
                'symptoms' => $pm->symptoms,
                'root_cause' => $pm->root_cause,
                'resolution' => $pm->resolution,
                'created_at' => $pm->created_at?->toIso8601String(),
                'vector_rank' => null,
                'fts_rank' => $idx + 1,
                'rrf_score' => 1.0 / (60 + $idx + 1),
            ])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fallbackCommitDiffs(
        string $queryText,
        ?string $serviceName,
        int $sinceMinutes,
        int $limit,
    ): array {
        $cutoff = now()->subMinutes(max(1, $sinceMinutes));
        $query = CommitDiff::query()->where('committed_at', '>=', $cutoff);

        if ($serviceName !== null && $serviceName !== '') {
            $svcLike = "%{$serviceName}%";
            $query->where(function ($q) use ($svcLike): void {
                $q->where('repo', 'like', $svcLike)
                    ->orWhere('message', 'like', $svcLike)
                    ->orWhere('diff_summary', 'like', $svcLike);
            });
        }

        $terms = array_values(array_filter(preg_split('/\s+/', trim($queryText)) ?: []));
        if ($terms !== []) {
            $query->where(function ($q) use ($terms): void {
                foreach ($terms as $term) {
                    $like = "%{$term}%";
                    $q->orWhere('message', 'like', $like)
                        ->orWhere('diff_summary', 'like', $like);
                }
            });
        }

        return $query->orderByDesc('committed_at')
            ->limit($limit)
            ->get()
            ->values()
            ->map(static fn (CommitDiff $commit, int $idx): array => [
                'sha' => $commit->sha,
                'repo' => $commit->repo,
                'author' => $commit->author,
                'message' => $commit->message,
                'changed_files' => $commit->changed_files,
                'diff_summary' => $commit->diff_summary,
                'committed_at' => $commit->committed_at?->toIso8601String(),
                'vector_rank' => null,
                'fts_rank' => $idx + 1,
                'rrf_score' => 1.0 / (60 + $idx + 1),
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function normalizeCommitRow(object $row, array $extra): array
    {
        return array_merge([
            'sha' => (string) $row->sha,
            'repo' => (string) $row->repo,
            'author' => (string) $row->author,
            'message' => (string) $row->message,
            'changed_files' => $row->changed_files,
            'diff_summary' => (string) $row->diff_summary,
            'committed_at' => (string) $row->committed_at,
        ], $extra);
    }

    /**
     * @param  array<int, float>  $vector
     */
    private function formatVector(array $vector): string
    {
        return '['.implode(',', array_map(static fn (float $v): string => (string) $v, $vector)).']';
    }
}
