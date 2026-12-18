<?php

namespace App\Services\Triage;

use App\Models\CommitDiff;
use App\Services\Llm\Exceptions\LlmProviderException;
use App\Services\Llm\Exceptions\TokenBudgetExceededException;
use App\Services\Llm\LlmClient;
use App\Services\Triage\Contracts\TriageRepository;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CommitDiffIngestor
{
    public function __construct(
        private readonly LlmClient $llm,
        private readonly TriageRepository $repository,
    ) {}

    /**
     * Embed (when possible) and persist a commit diff record.
     *
     * @param  array<int, string>  $changedFiles
     * @return array{commit: CommitDiff, embedded: bool, dimensions: int}
     */
    public function ingest(
        string $sha,
        string $repo,
        string $author,
        string $message,
        array $changedFiles,
        string $diffSummary,
        mixed $committedAt = null,
    ): array {
        $normalizedSha = Str::limit(trim($sha), 40, '');
        $embedding = null;
        $dimensions = 0;

        try {
            $embedResponse = $this->llm->embed("{$message}\n\n{$diffSummary}");
            $embedding = $embedResponse->vector;
            $dimensions = count($embedding);
        } catch (LlmProviderException | TokenBudgetExceededException | ConnectionException | GuzzleException $e) {
            Log::warning('Failed to generate embedding for incoming commit diff; storing without vector.', [
                'sha' => $normalizedSha,
                'error' => $e->getMessage(),
            ]);
        }

        $commit = $this->repository->upsertCommitDiff($normalizedSha, [
            'repo' => Str::limit(trim($repo), 255, ''),
            'author' => Str::limit(trim($author), 128, ''),
            'message' => $message,
            'changed_files' => array_values(array_unique(array_filter(array_map('strval', $changedFiles)))),
            'diff_summary' => $diffSummary,
            'committed_at' => $committedAt ?? now(),
            'embedding' => $embedding,
        ]);

        return [
            'commit' => $commit,
            'embedded' => $embedding !== null,
            'dimensions' => $dimensions,
        ];
    }

    /**
     * Normalize and ingest a single push commit from a Git provider webhook.
     *
     * @param  array<string, mixed>  $commitItem
     * @return array{sha: string, repo: string, embedded: bool, dimensions: int}
     */
    public function ingestProviderPushCommit(
        string $providerLabel,
        string $repo,
        string $ref,
        string $fallbackAuthor,
        array $commitItem,
    ): array {
        $added = array_values((array) ($commitItem['added'] ?? []));
        $modified = array_values((array) ($commitItem['modified'] ?? []));
        $removed = array_values((array) ($commitItem['removed'] ?? []));
        $changedFiles = array_values(array_unique(array_merge($added, $modified, $removed)));

        $author = (string) (
            $commitItem['author']['username']
            ?? $commitItem['author']['name']
            ?? $fallbackAuthor
        );

        $diffSummary = $this->formatPushDiffSummary(
            providerLabel: $providerLabel,
            ref: $ref,
            added: $added,
            modified: $modified,
            removed: $removed,
        );

        $result = $this->ingest(
            sha: (string) $commitItem['id'],
            repo: $repo,
            author: $author,
            message: (string) $commitItem['message'],
            changedFiles: $changedFiles,
            diffSummary: $diffSummary,
            committedAt: $commitItem['timestamp'] ?? null,
        );

        return [
            'sha' => $result['commit']->sha,
            'repo' => $repo,
            'embedded' => $result['embedded'],
            'dimensions' => $result['dimensions'],
        ];
    }

    /**
     * @param  array<int, string>  $added
     * @param  array<int, string>  $modified
     * @param  array<int, string>  $removed
     */
    private function formatPushDiffSummary(
        string $providerLabel,
        string $ref,
        array $added,
        array $modified,
        array $removed,
    ): string {
        $lines = ["{$providerLabel} on {$ref}"];

        foreach ($added as $path) {
            $lines[] = "+ {$path} (added)";
        }
        foreach ($modified as $path) {
            $lines[] = "~ {$path} (modified)";
        }
        foreach ($removed as $path) {
            $lines[] = "- {$path} (removed)";
        }

        return implode("\n", $lines);
    }
}
