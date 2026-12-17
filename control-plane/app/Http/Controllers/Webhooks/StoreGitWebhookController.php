<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreGitWebhookRequest;
use App\Http\Resources\GitWebhookResource;
use App\Services\Llm\Exceptions\LlmProviderException;
use App\Services\Llm\Exceptions\TokenBudgetExceededException;
use App\Services\Llm\LlmClient;
use App\Services\Triage\Contracts\TriageRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class StoreGitWebhookController extends Controller
{
    public function __invoke(
        StoreGitWebhookRequest $request,
        LlmClient $llm,
        TriageRepository $repository,
    ): JsonResponse {
        $validated = $request->validated();

        $embedding = null;
        $dimensions = 0;

        try {
            $embedText = $validated['message']."\n\n".$validated['diff_summary'];
            $embedResponse = $llm->embed($embedText);
            $embedding = $embedResponse->vector;
            $dimensions = count($embedding);
        } catch (LlmProviderException|TokenBudgetExceededException $e) {
            Log::warning('Failed to generate embedding for incoming commit diff; storing without vector.', [
                'sha' => $validated['sha'],
                'error' => $e->getMessage(),
            ]);
        }

        $commit = $repository->upsertCommitDiff($validated['sha'], [
            'repo' => $validated['repo'],
            'author' => $validated['author'],
            'message' => $validated['message'],
            'changed_files' => array_values($validated['changed_files']),
            'diff_summary' => $validated['diff_summary'],
            'committed_at' => $validated['committed_at'] ?? now(),
            'embedding' => $embedding,
        ]);

        return (new GitWebhookResource($commit, $embedding !== null, $dimensions))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }
}
