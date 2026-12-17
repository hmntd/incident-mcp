<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;

class EpisodeCollection extends ResourceCollection
{
    public $collects = EpisodeResource::class;

    public static $wrap = 'episodes';

    /**
     * @return array<int, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->collection->map(
            static fn (EpisodeResource $resource): array => $resource->resolve($request)
        )->values()->all();
    }
}
