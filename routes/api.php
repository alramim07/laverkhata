<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\StoreController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('auth/login', [AuthController::class, 'login']);

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('auth/credentials', [AuthController::class, 'credentials']);
        Route::post('auth/logout', [AuthController::class, 'logout']);

        Route::middleware('must.change.credentials')->get('me', [AuthController::class, 'me']);

        Route::post('stores', [StoreController::class, 'store'])
            ->middleware('must.change.credentials');
    });
});
