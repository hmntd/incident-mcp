<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreGitHubWebhookRequest;
use App\Http\Resources\ProviderWebhookResource;
use App\Services\Triage\CommitDiffIngestor;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class StoreGitHubWebhookController extends Controller
{
    public function __invoke(
        StoreGitHubWebhookRequest $request,
        CommitDiffIngestor $ingestor,
    ): JsonResponse {
        $event = $request->githubEvent();
        if ($event !== 'push') {
            return (new ProviderWebhookResource('github', $event, []))
                ->response()
                ->setStatusCode(HttpResponse::HTTP_OK);
        }

        $validated = $request->validated();
        $repo = (string) ($validated['repository']['full_name'] ?? $validated['repository']['name'] ?? 'unknown/repo');
        $ref = (string) ($validated['ref'] ?? 'refs/heads/main');
        $fallbackAuthor = (string) ($validated['pusher']['name'] ?? 'github-pusher');

        $rawCommits = $validated['commits'] ?? [];
        if ($rawCommits === [] && ! empty($validated['head_commit'])) {
            $rawCommits = [$validated['head_commit']];
        }

        $ingestedCommits = [];
        foreach ($rawCommits as $item) {
            $ingestedCommits[] = $ingestor->ingestProviderPushCommit(
                providerLabel: 'GitHub push',
                repo: $repo,
                ref: $ref,
                fallbackAuthor: $fallbackAuthor,
                commitItem: $item,
            );
        }

        $statusCode = $ingestedCommits === []
            ? HttpResponse::HTTP_OK
            : HttpResponse::HTTP_CREATED;

        return (new ProviderWebhookResource('github', $event, $ingestedCommits))
            ->response()
            ->setStatusCode($statusCode);
    }
}
