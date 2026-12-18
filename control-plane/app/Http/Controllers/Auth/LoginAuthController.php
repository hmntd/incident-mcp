<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginAuthRequest;
use App\Http\Resources\AuthStatusResource;
use App\Services\Auth\ControlPlaneAuthorizer;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class LoginAuthController extends Controller
{
    public function __invoke(LoginAuthRequest $request, ControlPlaneAuthorizer $authorizer): JsonResponse
    {
        if (! $authorizer->isTokenEnabled()) {
            return response()->json(
                ['error' => 'Bearer token login is not enabled on this server.'],
                HttpResponse::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $token = trim((string) $request->validated('token'));
        if (! $authorizer->verifyToken($token)) {
            return response()->json(
                ['error' => 'Invalid access token.'],
                HttpResponse::HTTP_UNAUTHORIZED,
            );
        }

        $cookie = cookie(
            name: $authorizer->cookieName(),
            value: $token,
            minutes: 60 * 24 * 7,
            path: '/',
            domain: null,
            secure: $request->isSecure(),
            httpOnly: true,
            raw: false,
            sameSite: 'lax',
        );

        return (new AuthStatusResource([
            'auth_enabled' => true,
            'authenticated' => true,
            'method' => 'cookie',
            'identity' => 'session-token',
            'token_enabled' => true,
            'sso_enabled' => $authorizer->isSsoEnabled(),
        ]))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_OK)
            ->withCookie($cookie);
    }
}
