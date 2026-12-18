<?php

namespace App\Services\Triage;

use App\Models\IncidentEpisode;
use App\Models\Postmortem;
use App\Services\Llm\Exceptions\LlmProviderException;
use App\Services\Llm\Exceptions\TokenBudgetExceededException;
use App\Services\Llm\LlmClient;
use App\Services\Triage\Contracts\TriageRepository;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

class PostmortemPublisher
{
    public function __construct(
        private readonly TriageRepository $repository,
        private readonly LlmClient $llm,
    ) {}

    /**
     * Persist a postmortem from an episode and compute its vector embedding when possible.
     *
     * @param  array{title: string, symptoms: string, root_cause: string, resolution: string}  $input
     * @return array{postmortem: Postmortem, embedded: bool, embedding_warning: ?string}
     */
    public function publishFromEpisode(IncidentEpisode $episode, array $input): array
    {
        $title = trim($input['title']);
        $symptoms = trim($input['symptoms']);
        $rootCause = trim($input['root_cause']);
        $resolution = trim($input['resolution']);

        $vector = null;
        $embedded = false;
        $embeddingWarning = null;

        try {
            $vector = $this->llm->embed("{$title}\n{$symptoms}\n{$rootCause}", $episode->id)->vector;
            $embedded = true;
        } catch (LlmProviderException|TokenBudgetExceededException|ConnectionException|GuzzleException $e) {
            $embeddingWarning = $e->getMessage();
            Log::warning('Saved postmortem without vector embedding; full-text search remains active.', [
                'episode_id' => $episode->id,
                'reason' => $embeddingWarning,
            ]);
        }

        $postmortem = $this->repository->upsertPostmortemForEpisode($episode->id, [
            'service_name' => $episode->service_name,
            'title' => $title,
            'symptoms' => $symptoms,
            'root_cause' => $rootCause,
            'resolution' => $resolution,
            'embedding' => $vector,
        ]);

        return [
            'postmortem' => $postmortem,
            'embedded' => $embedded,
            'embedding_warning' => $embeddingWarning,
        ];
    }
}
