<?php

namespace App\Jobs;

use App\Models\CommitDiff;
use App\Models\IncidentEpisode;
use App\Models\TelemetryEvent;
use App\Services\Llm\Exceptions\LlmProviderException;
use App\Services\Llm\Exceptions\TokenBudgetExceededException;
use App\Services\Llm\LlmClient;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Triage\Contracts\TriageRepository;
use App\Services\Triage\HybridSearchService;
use App\Services\Triage\SandboxVerifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class TriageIncidentJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [10, 30, 60];

    public function __construct(public readonly string $episodeId) {}

    public function handle(
        TriageRepository $repository,
        LlmClient $llm,
        HybridSearchService $search,
        SandboxVerifier $verifier,
        ?NotificationDispatcher $notifications = null,
    ): void {
        $episode = $repository->findEpisode($this->episodeId);
        if ($episode === null || $episode->status === IncidentEpisode::STATUS_RESOLVED) {
            return;
        }

        if (! $llm->isConfigured()) {
            Log::warning('Skipping autonomous triage because no LLM driver is configured.', [
                'episode_id' => $episode->id,
            ]);
            $this->resetStatusToOpen($repository, $episode);

            return;
        }

        $episode->status = IncidentEpisode::STATUS_TRIAGING;
        $repository->saveEpisode($episode);

        try {
            $events = $repository->recentTelemetryForEpisode(
                $episode->service_name,
                $episode->fingerprint,
                10,
            );

            $queryText = $this->buildQueryText($episode, $events);
            $queryEmbedding = $this->embedQuery($llm, $queryText, $episode->id);

            $searchMatches = $search->searchAll($queryText, $queryEmbedding, $episode->service_name, 5);
            $recentCommits = $repository->recentCommits(10);

            $systemPrompt = $this->buildSystemPrompt();
            $userPrompt = $this->buildUserPrompt($episode, $events, $searchMatches, $recentCommits);

            $llmResponse = $llm->complete($systemPrompt, $userPrompt, $episode->id, true);
            $parsed = $this->decodeReport($llmResponse->content);

            $suggestedPatch = is_string($parsed['suggested_patch'] ?? null)
                ? trim($parsed['suggested_patch'])
                : '';

            $verification = $verifier->verify($suggestedPatch !== '' ? $suggestedPatch : null);

            $suspectedCommit = trim((string) ($parsed['suspected_commit'] ?? ''));
            if ($suspectedCommit === '' && ! empty($searchMatches['commits'][0]['sha'])) {
                $suspectedCommit = (string) $searchMatches['commits'][0]['sha'];
            }

            $report = [
                'summary' => (string) ($parsed['summary'] ?? $episode->title),
                'root_cause' => (string) ($parsed['root_cause'] ?? ''),
                'confidence' => $parsed['confidence'] ?? null,
                'suspected_commit' => $suspectedCommit !== '' ? Str::limit($suspectedCommit, 40, '') : null,
                'remediation_steps' => array_values((array) ($parsed['remediation_steps'] ?? [])),
                'suggested_patch' => $suggestedPatch !== '' ? $suggestedPatch : null,
                'verification' => $verification->toArray(),
                'matched_postmortems' => $searchMatches['postmortems'],
                'matched_commits' => $searchMatches['commits'],
                'model' => $llmResponse->model,
                'driver' => $llmResponse->driver,
                'triaged_at' => now()->toIso8601String(),
            ];

            // Reload episode so tokens_consumed incremented by TokenBudgetGuard is preserved
            $episode = $repository->findEpisode($episode->id) ?? $episode;
            $episode->suspected_commit = $report['suspected_commit'];
            $episode->root_cause_report = json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
            $episode->status = $verification->verified
                ? IncidentEpisode::STATUS_MITIGATED
                : IncidentEpisode::STATUS_OPEN;
            $repository->saveEpisode($episode);

            $dispatcher = $notifications ?? app(NotificationDispatcher::class);
            if ($verification->verified && $dispatcher->hasEnabledChannels()) {
                SendIncidentNotificationJob::dispatch(
                    $dispatcher->buildPatchVerified($episode, $report)->toArray(),
                )->onQueue((string) config('triage.stream.queue', 'triage'));
            }
        } catch (TokenBudgetExceededException $e) {
            Log::warning('Incident triage halted by token budget guard.', [
                'episode_id' => $episode->id,
                'error' => $e->getMessage(),
            ]);
            $this->resetStatusToOpen($repository, $episode);
        } catch (Throwable $e) {
            $this->resetStatusToOpen($repository, $episode);
            throw $e;
        }
    }

    /**
     * @param  Collection<int, TelemetryEvent>  $events
     */
    private function buildQueryText(IncidentEpisode $episode, mixed $events): string
    {
        $parts = [$episode->service_name, $episode->title];

        $latest = $events->first();
        if ($latest !== null) {
            $parts[] = (string) $latest->message;
            if (is_string($latest->stack_trace) && $latest->stack_trace !== '') {
                $parts[] = Str::limit($latest->stack_trace, 600, '');
            }
        }

        return implode("\n", array_filter($parts));
    }

    /**
     * @return array<int, float>|null
     */
    private function embedQuery(LlmClient $llm, string $queryText, string $episodeId): ?array
    {
        try {
            return $llm->embed($queryText, $episodeId)->vector;
        } catch (LlmProviderException $e) {
            Log::warning('Embedding lookup failed during triage; continuing with FTS/recent commits.', [
                'episode_id' => $episodeId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function buildSystemPrompt(): string
    {
        return <<<'PROMPT'
You are an expert SRE and Staff Software Engineer performing autonomous incident root-cause analysis.
Analyze the telemetry events, recent commits, and historical postmortems provided by the user.
Respond ONLY with a valid JSON object matching this exact schema:
{
  "summary": "Short 1-2 sentence executive summary of the outage.",
  "root_cause": "Technical explanation citing specific files, commits, or configuration causes.",
  "confidence": 0.0,
  "suspected_commit": "40-char commit SHA or empty string if none.",
  "remediation_steps": ["Actionable step 1", "Actionable step 2"],
  "suggested_patch": "Valid unified diff patch (git diff style starting with --- a/... +++ b/...) or empty string if no code patch is warranted."
}
PROMPT;
    }

    /**
     * @param  Collection<int, TelemetryEvent>  $events
     * @param  array{postmortems: array<int, array<string, mixed>>, commits: array<int, array<string, mixed>>}  $searchMatches
     * @param  Collection<int, CommitDiff>  $recentCommits
     */
    private function buildUserPrompt(
        IncidentEpisode $episode,
        mixed $events,
        array $searchMatches,
        mixed $recentCommits,
    ): string {
        $context = [
            'episode' => [
                'id' => $episode->id,
                'service_name' => $episode->service_name,
                'fingerprint' => $episode->fingerprint,
                'title' => $episode->title,
                'occurrence_count' => $episode->occurrence_count,
                'first_seen_at' => $episode->first_seen_at?->toIso8601String(),
                'last_seen_at' => $episode->last_seen_at?->toIso8601String(),
            ],
            'recent_telemetry' => $events->map(static fn (TelemetryEvent $e): array => [
                'time' => $e->time?->toIso8601String(),
                'trace_id' => $e->trace_id,
                'span_id' => $e->span_id,
                'severity' => $e->severity,
                'message' => $e->message,
                'stack_trace' => $e->stack_trace,
                'duration_ms' => $e->duration_ms,
                'attributes' => $e->attributes,
            ])->all(),
            'hybrid_matched_postmortems' => $searchMatches['postmortems'],
            'hybrid_matched_commits' => $searchMatches['commits'],
            'recent_commits' => $recentCommits->map(static fn (CommitDiff $c): array => [
                'sha' => $c->sha,
                'repo' => $c->repo,
                'author' => $c->author,
                'message' => $c->message,
                'changed_files' => $c->changed_files,
                'diff_summary' => $c->diff_summary,
                'committed_at' => $c->committed_at?->toIso8601String(),
            ])->all(),
        ];

        return json_encode($context, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeReport(string $rawContent): array
    {
        $trimmed = trim($rawContent);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $trimmed, $matches) === 1) {
            $trimmed = $matches[1];
        }

        $decoded = json_decode($trimmed, true);

        return is_array($decoded) ? $decoded : [
            'summary' => Str::limit($trimmed, 500),
            'root_cause' => $trimmed,
            'confidence' => null,
            'suspected_commit' => '',
            'remediation_steps' => [],
            'suggested_patch' => '',
        ];
    }

    private function resetStatusToOpen(TriageRepository $repository, IncidentEpisode $episode): void
    {
        if ($episode->status === IncidentEpisode::STATUS_TRIAGING) {
            $episode->status = IncidentEpisode::STATUS_OPEN;
            $repository->saveEpisode($episode);
        }
    }
}
