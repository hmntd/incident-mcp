<?php

use App\Http\Controllers\Episodes\ListEpisodesController;
use App\Http\Controllers\Episodes\ResolveEpisodeController;
use App\Http\Controllers\Episodes\ShowEpisodeController;
use App\Http\Controllers\Stats\ShowStatsController;
use App\Http\Controllers\Webhooks\StoreGitWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/episodes', ListEpisodesController::class);
Route::get('/episodes/{id}', ShowEpisodeController::class);
Route::post('/episodes/{id}/resolve', ResolveEpisodeController::class);
Route::get('/stats', ShowStatsController::class);
Route::post('/webhooks/git', StoreGitWebhookController::class);
