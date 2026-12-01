<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\ClientController;
use App\Http\Controllers\Api\V1\FirmController;
use App\Http\Controllers\Api\V1\MatterController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\CalculationController;
use Illuminate\Support\Facades\Route;

Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:auth');

Route::get('/logos/{firm}/{file}', [FirmController::class, 'logoFile']);

Route::middleware(['auth:web', 'active'])->group(function (): void {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::patch('/auth/me', [AuthController::class, 'update']);

    Route::get('/users', [UserController::class, 'index']);
    Route::post('/users', [UserController::class, 'store']);
    Route::match(['put', 'patch'], '/users/{user}', [UserController::class, 'update']);

    Route::get('/clients', [ClientController::class, 'index']);
    Route::post('/clients', [ClientController::class, 'store']);
    Route::get('/clients/{client}', [ClientController::class, 'show']);
    Route::match(['put', 'patch'], '/clients/{client}', [ClientController::class, 'update']);
    Route::delete('/clients/{client}', [ClientController::class, 'destroy']);

    Route::get('/matters', [MatterController::class, 'index']);
    Route::post('/matters', [MatterController::class, 'store']);
    Route::get('/matters/{matter}', [MatterController::class, 'show']);
    Route::match(['put', 'patch'], '/matters/{matter}', [MatterController::class, 'update']);
    Route::delete('/matters/{matter}', [MatterController::class, 'destroy']);
    Route::get('/matters/{matter}/billing-summary', [MatterController::class, 'billingSummary']);

    Route::get('/firm', [FirmController::class, 'show']);
    Route::match(['put', 'patch'], '/firm', [FirmController::class, 'update']);
    Route::post('/firm/logo', [FirmController::class, 'uploadLogo']);
    Route::delete('/firm/logo', [FirmController::class, 'destroyLogo']);

    Route::get('/order/versions', [OrderController::class, 'versions']);
    Route::get('/order/matter-types', [OrderController::class, 'matterTypes']);
    Route::get('/order/rules', [OrderController::class, 'rules']);
    Route::get('/order/addons', [OrderController::class, 'addOns']);

    Route::post('/estimates/calculate', [CalculationController::class, 'estimate'])->middleware('throttle:calculate');
    Route::post('/bills/calculate', [CalculationController::class, 'bill'])->middleware('throttle:calculate');
});