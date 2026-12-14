<?php

use App\Http\Controllers\GitWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/git', [GitWebhookController::class, 'store']);
