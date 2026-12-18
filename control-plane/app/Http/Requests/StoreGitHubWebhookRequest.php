<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class StoreGitHubWebhookRequest extends FormRequest
{
    public function authorize(): bool
    {
        $secret = config('triage.webhooks.github_secret');
        if (! is_string($secret) || $secret === '') {
            return true;
        }

        $signature = (string) $this->header('X-Hub-Signature-256', '');
        if (! str_starts_with($signature, 'sha256=')) {
            return false;
        }

        $expected = 'sha256='.hash_hmac('sha256', $this->getContent(), $secret);

        return hash_equals($expected, $signature);
    }

    protected function failedAuthorization(): void
    {
        throw new HttpResponseException(
            response()->json(
                ['error' => 'Invalid GitHub webhook signature.'],
                HttpResponse::HTTP_UNAUTHORIZED,
            )
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->githubEvent() === 'ping') {
            return [
                'zen' => ['nullable', 'string'],
            ];
        }

        return [
            'ref' => ['nullable', 'string', 'max:255'],
            'repository' => ['required', 'array'],
            'repository.full_name' => ['required_without:repository.name', 'nullable', 'string', 'max:255'],
            'repository.name' => ['required_without:repository.full_name', 'nullable', 'string', 'max:255'],
            'pusher' => ['nullable', 'array'],
            'pusher.name' => ['nullable', 'string', 'max:128'],
            'commits' => ['sometimes', 'array'],
            'commits.*.id' => ['required', 'string', 'max:40'],
            'commits.*.message' => ['required', 'string'],
            'commits.*.timestamp' => ['nullable', 'date'],
            'commits.*.author' => ['nullable', 'array'],
            'commits.*.author.name' => ['nullable', 'string', 'max:128'],
            'commits.*.author.username' => ['nullable', 'string', 'max:128'],
            'commits.*.added' => ['sometimes', 'array'],
            'commits.*.added.*' => ['string'],
            'commits.*.modified' => ['sometimes', 'array'],
            'commits.*.modified.*' => ['string'],
            'commits.*.removed' => ['sometimes', 'array'],
            'commits.*.removed.*' => ['string'],
            'head_commit' => ['nullable', 'array'],
            'head_commit.id' => ['required_with:head_commit', 'string', 'max:40'],
            'head_commit.message' => ['required_with:head_commit', 'string'],
            'head_commit.timestamp' => ['nullable', 'date'],
            'head_commit.author' => ['nullable', 'array'],
            'head_commit.author.name' => ['nullable', 'string', 'max:128'],
            'head_commit.author.username' => ['nullable', 'string', 'max:128'],
            'head_commit.added' => ['sometimes', 'array'],
            'head_commit.added.*' => ['string'],
            'head_commit.modified' => ['sometimes', 'array'],
            'head_commit.modified.*' => ['string'],
            'head_commit.removed' => ['sometimes', 'array'],
            'head_commit.removed.*' => ['string'],
        ];
    }

    public function githubEvent(): string
    {
        return strtolower(trim((string) $this->header('X-GitHub-Event', 'push')));
    }
}
