<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Mailx\MineController;

// /api/client/extensions/mail: everybody about themselves.
Route::get('/', [MineController::class, 'show']);
Route::put('/', [MineController::class, 'save'])->middleware('throttle:30,1,mail-mine');
