<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Mailx\LettersController;
use Mailx\LookController;
use Mailx\SendingsController;
use Mailx\SentController;

// /api/admin/extensions/mail, administrators only. Each action also asks whether this one may write.
Route::get('/', [LettersController::class, 'index']);
Route::get('/letters/{kind}', [LettersController::class, 'show'])->where('kind', '[a-z_]+');
Route::get('/letters/{kind}/original', [LettersController::class, 'original'])->where('kind', '[a-z_]+');
Route::get('/letters/{kind}/{language}/start', [LettersController::class, 'start'])->where(['kind' => '[a-z_]+', 'language' => '[a-z]{2}']);
Route::get('/find', [LettersController::class, 'find']);
Route::get('/sendings', [SendingsController::class, 'index']);
Route::get('/sendings/{sending}', [SendingsController::class, 'show'])->whereNumber('sending');
Route::get('/sendings/{sending}/people', [SendingsController::class, 'people'])->whereNumber('sending');
Route::get('/sent', [SentController::class, 'index']);
Route::get('/look', [LookController::class, 'show']);
Route::get('/pictures/{picture}', [LookController::class, 'picture'])->whereNumber('picture');

// The panel counts a limit without a name of its own for all extensions together: used up here, it would shut the pages of others.
Route::middleware('throttle:120,1,mail-see')->group(function (): void {
    Route::post('/preview', [LettersController::class, 'preview']);
    Route::post('/audience', [SendingsController::class, 'audience']);
});
Route::middleware('throttle:60,1,mail-do')->group(function (): void {
    Route::put('/letters/{kind}/{language}', [LettersController::class, 'save'])->where(['kind' => '[a-z_]+', 'language' => '[a-z]{2}']);
    Route::delete('/letters/{kind}/{language}', [LettersController::class, 'drop'])->where(['kind' => '[a-z_]+', 'language' => '[a-z]{2}']);
    Route::post('/letters/{kind}/switch', [LettersController::class, 'switch'])->where('kind', '[a-z_]+');
    Route::post('/sendings', [SendingsController::class, 'make']);
    Route::put('/sendings/{sending}', [SendingsController::class, 'save'])->whereNumber('sending');
    Route::delete('/sendings/{sending}', [SendingsController::class, 'drop'])->whereNumber('sending');
    Route::post('/sendings/{sending}/copy', [SendingsController::class, 'copy'])->whereNumber('sending');
    Route::post('/sendings/{sending}/send', [SendingsController::class, 'send'])->whereNumber('sending');
    Route::post('/sendings/{sending}/again', [SendingsController::class, 'again'])->whereNumber('sending');
    Route::post('/sendings/{sending}/{to}', [SendingsController::class, 'turn'])->whereNumber('sending')->whereIn('to', ['pause', 'go', 'stop', 'back']);
    Route::put('/look', [LookController::class, 'save']);
    Route::put('/writers', [LookController::class, 'writers']);
    Route::post('/pictures', [LookController::class, 'take']);
    Route::post('/sent/{row}/again', [SentController::class, 'again'])->whereNumber('row');
});
Route::middleware('throttle:10,1,mail-out')->group(function (): void {
    Route::post('/test', [LettersController::class, 'test']);
    Route::post('/check', [LookController::class, 'check']);
});
