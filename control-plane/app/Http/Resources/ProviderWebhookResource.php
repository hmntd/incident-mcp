<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProviderWebhookResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @param  array<int, array<string, mixed>>  $commits
     */
    public function __construct(
        private readonly string $provider,
        private readonly string $event,
        private readonly array $commits,
    ) {
        parent::__construct($commits);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'provider' => $this->provider,
            'event' => $this->event,
            'ingested' => count($this->commits),
            'commits' => $this->commits,
        ];
    }
}
