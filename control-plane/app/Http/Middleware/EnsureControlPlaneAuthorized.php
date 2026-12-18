<?php

namespace App\Http\Middleware;

use App\Services\Auth\ControlPlaneAuthorizer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class EnsureControlPlaneAuthorized
{
    public function __construct(private readonly ControlPlaneAuthorizer $authorizer) {}

    public function handle(Request $request, Closure $next): HttpResponse
    {
        $result = $this->authorizer->authorize($request);
        if ($result['authorized']) {
            return $next($request);
        }

        return response()
            ->json(
                [
                    'error' => 'Unauthorized.',
                    'auth_required' => true,
                ],
                HttpResponse::HTTP_UNAUTHORIZED,
            )
            ->header('WWW-Authenticate', 'Bearer');
    }
}
