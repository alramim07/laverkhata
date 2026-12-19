<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BrandController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\ManagerController;
use App\Http\Controllers\Api\OwnerDashboardController;
use App\Http\Controllers\Api\StoreController;
use App\Http\Controllers\Api\TillSwitchController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('auth/login', [AuthController::class, 'login']);

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('auth/credentials', [AuthController::class, 'credentials']);
        Route::post('auth/logout', [AuthController::class, 'logout']);

        Route::middleware('must.change.credentials')->get('me', [AuthController::class, 'me']);
        Route::get('owner/summary', [OwnerDashboardController::class, 'summary'])
            ->middleware('must.change.credentials');

        Route::post('stores', [StoreController::class, 'store'])
            ->middleware('must.change.credentials');

        Route::post('managers', [ManagerController::class, 'store'])
            ->middleware('must.change.credentials');
        Route::delete('managers/{manager}', [ManagerController::class, 'destroy'])
            ->middleware('must.change.credentials');
        Route::post('till/switch', [TillSwitchController::class, 'switch'])
            ->middleware('must.change.credentials');

        Route::get('categories', [CategoryController::class, 'index'])
            ->middleware('must.change.credentials');
        Route::post('categories', [CategoryController::class, 'store'])
            ->middleware('must.change.credentials');
        Route::delete('categories/{category}', [CategoryController::class, 'destroy'])
            ->middleware('must.change.credentials');

        Route::get('brands', [BrandController::class, 'index'])
            ->middleware('must.change.credentials');
        Route::post('brands', [BrandController::class, 'store'])
            ->middleware('must.change.credentials');
        Route::delete('brands/{brand}', [BrandController::class, 'destroy'])
            ->middleware('must.change.credentials');
    });
});
