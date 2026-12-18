<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\AuthStatusResource;
use App\Services\Auth\ControlPlaneAuthorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class ShowAuthStatusController extends Controller
{
    public function __invoke(Request $request, ControlPlaneAuthorizer $authorizer): JsonResponse
    {
        $result = $authorizer->authorize($request);

        return (new AuthStatusResource([
            'auth_enabled' => $authorizer->isAuthEnabled(),
            'authenticated' => $result['authorized'],
            'method' => $result['method'],
            'identity' => $result['identity'],
            'token_enabled' => $authorizer->isTokenEnabled(),
            'sso_enabled' => $authorizer->isSsoEnabled(),
        ]))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_OK);
    }
}
