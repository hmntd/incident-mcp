<?php

namespace App\Providers;

use App\Services\Llm\Contracts\BudgetStore;
use App\Services\Llm\RedisBudgetStore;
use App\Services\Triage\Contracts\TriageRepository;
use App\Services\Triage\EloquentTriageRepository;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(BudgetStore::class, RedisBudgetStore::class);
        $this->app->bind(TriageRepository::class, EloquentTriageRepository::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
