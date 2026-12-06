<?php

use Illuminate\Support\Facades\Route;

// The API has no pages of its own: send visitors to the frontend.
Route::get('/', function () {
    return redirect(config('app.frontend_url'));
});
