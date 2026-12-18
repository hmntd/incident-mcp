<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreGitWebhookRequest;
use App\Http\Resources\GitWebhookResource;
use App\Services\Triage\CommitDiffIngestor;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class StoreGitWebhookController extends Controller
{
    public function __invoke(
        StoreGitWebhookRequest $request,
        CommitDiffIngestor $ingestor,
    ): JsonResponse {
        $validated = $request->validated();

        $result = $ingestor->ingest(
            sha: $validated['sha'],
            repo: $validated['repo'],
            author: $validated['author'],
            message: $validated['message'],
            changedFiles: $validated['changed_files'],
            diffSummary: $validated['diff_summary'],
            committedAt: $validated['committed_at'] ?? null,
        );

        return (new GitWebhookResource($result['commit'], $result['embedded'], $result['dimensions']))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }
}
