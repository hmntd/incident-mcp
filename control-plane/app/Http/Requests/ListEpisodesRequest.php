<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ListEpisodesRequest extends FormRequest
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
            'status' => ['nullable', 'string', 'in:all,active,open,triaging,mitigated,resolved'],
            'service_name' => ['nullable', 'string', 'max:128'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ];
    }

    public function statusFilter(): ?string
    {
        $status = $this->validated('status');
        if (! is_string($status)) {
            return null;
        }

        $trimmed = trim($status);

        return $trimmed === '' || $trimmed === 'all' ? null : $trimmed;
    }

    public function serviceNameFilter(): ?string
    {
        $service = $this->validated('service_name');
        if (! is_string($service)) {
            return null;
        }

        $trimmed = trim($service);

        return $trimmed === '' ? null : $trimmed;
    }

    public function limitValue(): int
    {
        $limit = $this->validated('limit');

        return $limit !== null ? (int) $limit : 50;
    }
}
