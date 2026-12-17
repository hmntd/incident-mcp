<?php

namespace App\Http\Resources;

use App\Models\CommitDiff;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CommitDiff
 */
class CommitDiffResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'sha' => $this->resource->sha,
            'repo' => $this->resource->repo,
            'author' => $this->resource->author,
            'message' => $this->resource->message,
            'changed_files' => $this->resource->changed_files,
            'diff_summary' => $this->resource->diff_summary,
            'committed_at' => $this->resource->committed_at?->toIso8601String(),
        ];
    }
}
