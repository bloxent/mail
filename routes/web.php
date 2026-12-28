<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;
use Mailx\MineController;

// /extensions/mail/off/...: from a letter, without a sign-in. The link is signed. Mail programs press the button without a visit to the
// panel before, so they have no token of a form.
Route::middleware('throttle:30,1,mail-off')->withoutMiddleware([PreventRequestForgery::class])->group(function (): void {
    Route::get('/off/{person}/{sign}', [MineController::class, 'link'])->whereUuid('person')->where('sign', '[0-9a-f]{40}');
    Route::post('/off/{person}/{sign}', [MineController::class, 'press'])->whereUuid('person')->where('sign', '[0-9a-f]{40}');
});
