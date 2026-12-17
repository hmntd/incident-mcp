<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class StoreGitWebhookRequest extends FormRequest
{
    public function authorize(): bool
    {
        $configuredSecret = config('triage.webhooks.git_secret');
        if (! is_string($configuredSecret) || $configuredSecret === '') {
            return true;
        }

        $provided = (string) $this->header('X-Webhook-Secret', '');

        return hash_equals($configuredSecret, $provided);
    }

    protected function failedAuthorization(): void
    {
        throw new HttpResponseException(
            response()->json(
                ['error' => 'Unauthorized webhook secret.'],
                HttpResponse::HTTP_UNAUTHORIZED,
            )
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'sha' => ['required', 'string', 'max:40'],
            'repo' => ['required', 'string', 'max:255'],
            'author' => ['required', 'string', 'max:128'],
            'message' => ['required', 'string'],
            'changed_files' => ['required', 'array'],
            'changed_files.*' => ['string'],
            'diff_summary' => ['required', 'string'],
            'committed_at' => ['nullable', 'date'],
        ];
    }
}
