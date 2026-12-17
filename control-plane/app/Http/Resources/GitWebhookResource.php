<?php

namespace App\Http\Resources;

use App\Models\CommitDiff;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GitWebhookResource extends JsonResource
{
    public static $wrap = null;

    public function __construct(
        private readonly CommitDiff $commit,
        private readonly bool $embedded,
        private readonly int $dimensions,
    ) {
        parent::__construct($commit);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'sha' => $this->commit->sha,
            'embedded' => $this->embedded,
            'dimensions' => $this->dimensions,
        ];
    }
}
