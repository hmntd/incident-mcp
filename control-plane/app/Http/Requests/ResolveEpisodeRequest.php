<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ResolveEpisodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'mitigation_pr_url' => ['nullable', 'string', 'max:2048'],
            'save_as_postmortem' => ['sometimes', 'boolean'],
            'postmortem' => ['required_if:save_as_postmortem,true', 'array'],
            'postmortem.title' => ['required_if:save_as_postmortem,true', 'string', 'max:255'],
            'postmortem.symptoms' => ['required_if:save_as_postmortem,true', 'string', 'max:10000'],
            'postmortem.root_cause' => ['required_if:save_as_postmortem,true', 'string', 'max:10000'],
            'postmortem.resolution' => ['required_if:save_as_postmortem,true', 'string', 'max:10000'],
        ];
    }
}
