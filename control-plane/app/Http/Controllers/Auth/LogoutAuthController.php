<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\AuthStatusResource;
use App\Services\Auth\ControlPlaneAuthorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class LogoutAuthController extends Controller
{
    public function __invoke(Request $request, ControlPlaneAuthorizer $authorizer): JsonResponse
    {
        $expiredCookie = cookie(
            name: $authorizer->cookieName(),
            value: '',
            minutes: -60,
            path: '/',
            domain: null,
            secure: $request->isSecure(),
            httpOnly: true,
            raw: false,
            sameSite: 'lax',
        );

        return (new AuthStatusResource([
            'auth_enabled' => $authorizer->isAuthEnabled(),
            'authenticated' => ! $authorizer->isAuthEnabled(),
            'method' => $authorizer->isAuthEnabled() ? 'none' : 'open',
            'identity' => null,
            'token_enabled' => $authorizer->isTokenEnabled(),
            'sso_enabled' => $authorizer->isSsoEnabled(),
        ]))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_OK)
            ->withCookie($expiredCookie);
    }
}
