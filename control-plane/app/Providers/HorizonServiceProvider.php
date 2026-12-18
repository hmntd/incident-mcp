<?php

namespace App\Providers;

use App\Services\Auth\ControlPlaneAuthorizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        parent::boot();

        Horizon::auth(function (Request $request): bool {
            $authorizer = app(ControlPlaneAuthorizer::class);
            if ($authorizer->isAuthEnabled()) {
                return $authorizer->authorize($request)['authorized'];
            }

            return $this->app->environment('local');
        });
    }

    /**
     * Register the Horizon gate.
     *
     * This gate determines who can access Horizon in non-local environments.
     */
    protected function gate(): void
    {
        Gate::define('viewHorizon', function ($user = null): bool {
            $authorizer = app(ControlPlaneAuthorizer::class);
            if ($authorizer->isAuthEnabled()) {
                return $authorizer->authorize(request())['authorized'];
            }

            return in_array(optional($user)->email, [
                //
            ]);
        });
    }
}
