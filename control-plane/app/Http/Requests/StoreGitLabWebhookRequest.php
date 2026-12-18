<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class StoreGitLabWebhookRequest extends FormRequest
{
    public function authorize(): bool
    {
        $secret = config('triage.webhooks.gitlab_secret');
        if (! is_string($secret) || $secret === '') {
            return true;
        }

        $provided = (string) $this->header('X-Gitlab-Token', '');

        return hash_equals($secret, $provided);
    }

    protected function failedAuthorization(): void
    {
        throw new HttpResponseException(
            response()->json(
                ['error' => 'Invalid GitLab webhook token.'],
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
            'object_kind' => ['required', 'string', 'max:64'],
            'ref' => ['nullable', 'string', 'max:255'],
            'user_name' => ['nullable', 'string', 'max:128'],
            'user_username' => ['nullable', 'string', 'max:128'],
            'project' => ['required', 'array'],
            'project.path_with_namespace' => ['required_without:project.name', 'nullable', 'string', 'max:255'],
            'project.name' => ['required_without:project.path_with_namespace', 'nullable', 'string', 'max:255'],
            'commits' => ['sometimes', 'array'],
            'commits.*.id' => ['required', 'string', 'max:40'],
            'commits.*.message' => ['required', 'string'],
            'commits.*.timestamp' => ['nullable', 'date'],
            'commits.*.author' => ['nullable', 'array'],
            'commits.*.author.name' => ['nullable', 'string', 'max:128'],
            'commits.*.added' => ['sometimes', 'array'],
            'commits.*.added.*' => ['string'],
            'commits.*.modified' => ['sometimes', 'array'],
            'commits.*.modified.*' => ['string'],
            'commits.*.removed' => ['sometimes', 'array'],
            'commits.*.removed.*' => ['string'],
        ];
    }
}
