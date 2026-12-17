<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('app');
});

Route::get('/episodes/{id}', function () {
    return view('app');
});
