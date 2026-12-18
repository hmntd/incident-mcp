<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AuthStatusResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'auth_enabled' => (bool) ($this->resource['auth_enabled'] ?? false),
            'authenticated' => (bool) ($this->resource['authenticated'] ?? false),
            'method' => (string) ($this->resource['method'] ?? 'open'),
            'identity' => $this->resource['identity'] ?? null,
            'token_enabled' => (bool) ($this->resource['token_enabled'] ?? false),
            'sso_enabled' => (bool) ($this->resource['sso_enabled'] ?? false),
        ];
    }
}
