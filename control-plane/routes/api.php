<?php

use App\Http\Controllers\Auth\LoginAuthController;
use App\Http\Controllers\Auth\LogoutAuthController;
use App\Http\Controllers\Auth\ShowAuthStatusController;
use App\Http\Controllers\Episodes\ListEpisodesController;
use App\Http\Controllers\Episodes\ResolveEpisodeController;
use App\Http\Controllers\Episodes\RetriageEpisodeController;
use App\Http\Controllers\Episodes\ShowEpisodeController;
use App\Http\Controllers\Stats\ShowStatsController;
use App\Http\Controllers\Webhooks\StoreGitHubWebhookController;
use App\Http\Controllers\Webhooks\StoreGitLabWebhookController;
use App\Http\Controllers\Webhooks\StoreGitWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/auth/status', ShowAuthStatusController::class);
Route::post('/auth/login', LoginAuthController::class);
Route::post('/auth/logout', LogoutAuthController::class);

Route::middleware('control-plane.auth')->group(function (): void {
    Route::get('/episodes', ListEpisodesController::class);
    Route::get('/episodes/{id}', ShowEpisodeController::class);
    Route::post('/episodes/{id}/resolve', ResolveEpisodeController::class);
    Route::post('/episodes/{id}/triage', RetriageEpisodeController::class);
    Route::get('/stats', ShowStatsController::class);
});

Route::post('/webhooks/git', StoreGitWebhookController::class);
Route::post('/webhooks/github', StoreGitHubWebhookController::class);
Route::post('/webhooks/gitlab', StoreGitLabWebhookController::class);
