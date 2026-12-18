<?php

namespace App\Services\Auth;

use Illuminate\Http\Request;

class ControlPlaneAuthorizer
{
    public const DEFAULT_COOKIE_NAME = 'incident_mcp_token';

    public function cookieName(): string
    {
        $configured = config('triage.auth.cookie_name', self::DEFAULT_COOKIE_NAME);

        return is_string($configured) && $configured !== '' ? $configured : self::DEFAULT_COOKIE_NAME;
    }

    public function isTokenEnabled(): bool
    {
        return $this->configuredToken() !== null;
    }

    public function isSsoEnabled(): bool
    {
        return $this->configuredSsoHeader() !== null;
    }

    public function isAuthEnabled(): bool
    {
        return $this->isTokenEnabled() || $this->isSsoEnabled();
    }

    public function verifyToken(string $candidate): bool
    {
        $expected = $this->configuredToken();
        if ($expected === null) {
            return false;
        }

        $trimmed = trim($candidate);
        if ($trimmed === '') {
            return false;
        }

        return hash_equals($expected, $trimmed);
    }

    /**
     * @return array{authorized: bool, identity: ?string, method: string}
     */
    public function authorize(Request $request): array
    {
        if (! $this->isAuthEnabled()) {
            return [
                'authorized' => true,
                'identity' => null,
                'method' => 'open',
            ];
        }

        $ssoIdentity = $this->resolveSsoIdentity($request);
        if ($ssoIdentity !== null) {
            return [
                'authorized' => true,
                'identity' => $ssoIdentity,
                'method' => 'sso',
            ];
        }

        $bearer = $request->bearerToken();
        if (is_string($bearer) && $this->verifyToken($bearer)) {
            return [
                'authorized' => true,
                'identity' => 'api-token',
                'method' => 'bearer',
            ];
        }

        $cookieVal = $request->cookie($this->cookieName());
        if (is_string($cookieVal) && $this->verifyToken($cookieVal)) {
            return [
                'authorized' => true,
                'identity' => 'session-token',
                'method' => 'cookie',
            ];
        }

        return [
            'authorized' => false,
            'identity' => null,
            'method' => 'none',
        ];
    }

    private function resolveSsoIdentity(Request $request): ?string
    {
        $headerName = $this->configuredSsoHeader();
        if ($headerName === null) {
            return null;
        }

        $rawValue = $request->header($headerName);
        if (! is_string($rawValue)) {
            return null;
        }

        $identity = trim($rawValue);
        if ($identity === '') {
            return null;
        }

        $allowed = (array) config('triage.auth.sso_allowed_emails', []);
        if ($allowed !== [] && ! in_array(strtolower($identity), $allowed, true)) {
            return null;
        }

        return $identity;
    }

    private function configuredToken(): ?string
    {
        $raw = config('triage.auth.api_token');
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function configuredSsoHeader(): ?string
    {
        $raw = config('triage.auth.sso_header');
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
    }
}
