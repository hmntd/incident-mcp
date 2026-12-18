<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreGitLabWebhookRequest;
use App\Http\Resources\ProviderWebhookResource;
use App\Services\Triage\CommitDiffIngestor;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class StoreGitLabWebhookController extends Controller
{
    public function __invoke(
        StoreGitLabWebhookRequest $request,
        CommitDiffIngestor $ingestor,
    ): JsonResponse {
        $validated = $request->validated();
        $event = strtolower((string) $validated['object_kind']);

        if ($event !== 'push') {
            return (new ProviderWebhookResource('gitlab', $event, []))
                ->response()
                ->setStatusCode(HttpResponse::HTTP_OK);
        }

        $repo = (string) ($validated['project']['path_with_namespace'] ?? $validated['project']['name'] ?? 'unknown/repo');
        $ref = (string) ($validated['ref'] ?? 'refs/heads/main');
        $fallbackAuthor = (string) ($validated['user_username'] ?? $validated['user_name'] ?? 'gitlab-pusher');

        $ingestedCommits = [];
        foreach ((array) ($validated['commits'] ?? []) as $item) {
            $ingestedCommits[] = $ingestor->ingestProviderPushCommit(
                providerLabel: 'GitLab push',
                repo: $repo,
                ref: $ref,
                fallbackAuthor: $fallbackAuthor,
                commitItem: $item,
            );
        }

        $statusCode = $ingestedCommits === []
            ? HttpResponse::HTTP_OK
            : HttpResponse::HTTP_CREATED;

        return (new ProviderWebhookResource('gitlab', $event, $ingestedCommits))
            ->response()
            ->setStatusCode($statusCode);
    }
}
