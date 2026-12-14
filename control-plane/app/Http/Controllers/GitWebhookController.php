<?php

namespace App\Http\Controllers;

use App\Services\Llm\Exceptions\LlmProviderException;
use App\Services\Llm\Exceptions\TokenBudgetExceededException;
use App\Services\Llm\LlmClient;
use App\Services\Triage\Contracts\TriageRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class GitWebhookController extends Controller
{
    public function store(Request $request, LlmClient $llm, TriageRepository $repository): JsonResponse
    {
        $configuredSecret = config('triage.webhooks.git_secret');
        if (is_string($configuredSecret) && $configuredSecret !== '') {
            $provided = (string) $request->header('X-Webhook-Secret', '');
            if (! hash_equals($configuredSecret, $provided)) {
                return response()->json(['error' => 'Unauthorized webhook secret.'], 401);
            }
        }

        $validated = $request->validate([
            'sha' => ['required', 'string', 'max:40'],
            'repo' => ['required', 'string', 'max:255'],
            'author' => ['required', 'string', 'max:128'],
            'message' => ['required', 'string'],
            'changed_files' => ['required', 'array'],
            'changed_files.*' => ['string'],
            'diff_summary' => ['required', 'string'],
            'committed_at' => ['nullable', 'date'],
        ]);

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

        return response()->json([
            'sha' => $commit->sha,
            'embedded' => $embedding !== null,
            'dimensions' => $dimensions,
        ], 201);
    }
}
