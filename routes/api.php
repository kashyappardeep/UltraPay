<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\KycController;
use App\Http\Controllers\Api\PasswordController;
use App\Http\Controllers\Api\PinController;
use App\Http\Controllers\Api\RateController;
use App\Http\Controllers\Api\RechargeController;
use App\Http\Controllers\Api\WalletController;
use App\Http\Middleware\ForceJsonResponse;
use Illuminate\Support\Facades\Route;

Route::middleware(ForceJsonResponse::class)->group(function () {

    // ---------- Register (bina login) ----------
    Route::post('/otp/send', [AuthController::class, 'sendOtp'])->middleware('throttle:5,1');
    Route::post('/otp/verify', [AuthController::class, 'verifyOtp'])->middleware('throttle:10,1');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');

    // ---------- Login ----------
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

    // ---------- Forgot password ----------
    Route::post('/password/forgot', [PasswordController::class, 'forgot'])->middleware('throttle:5,1');
    Route::post('/password/verify-otp', [PasswordController::class, 'verifyOtp'])->middleware('throttle:10,1');
    Route::post('/password/reset', [PasswordController::class, 'reset'])->middleware('throttle:5,1');

    // ---------- ANB rate (bina login bhi dikh sakta hai) ----------
    Route::get('/rate', [RateController::class, 'current']);
    Route::get('/rate/history', [RateController::class, 'history']);

    // ---------- Login ke baad (Bearer token) ----------
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);

        Route::post('/pin/verify', [PinController::class, 'verify'])->middleware('throttle:10,1');
        Route::post('/pin/change', [PinController::class, 'change'])->middleware('throttle:5,1');

        // Forgot PIN step 1+2: token wala user hi OTP mangwa sakta hai
        Route::post('/pin/forgot', [PinController::class, 'forgot'])->middleware('throttle:5,1');
        Route::post('/pin/verify-otp', [PinController::class, 'verifyOtp'])->middleware('throttle:10,1');
        // step 3: body me pin_reset_token + Bearer token dono
        Route::post('/pin/reset', [PinController::class, 'reset'])->middleware('throttle:5,1');

        // KYC verification (fund add karne se pehle)
        Route::get('/kyc', [KycController::class, 'show']);
        Route::post('/kyc', [KycController::class, 'store'])->middleware('throttle:10,1');

        // Wallet + Add fund
        Route::get('/wallet', [WalletController::class, 'wallet']);
        Route::post('/deposit', [WalletController::class, 'createDeposit'])->middleware('throttle:10,1');
        Route::get('/deposit/{id}', [WalletController::class, 'showDeposit'])->whereNumber('id');
        Route::get('/deposits', [WalletController::class, 'deposits']);

        // DTH
        Route::post('/dth', [RechargeController::class, 'storeDth'])->middleware('throttle:10,1');
        Route::get('/dth/{orderId}/status', [RechargeController::class, 'statusDth'])->middleware('throttle:30,1');

        // Recharge
        Route::post('/recharge', [RechargeController::class, 'store'])->middleware('throttle:10,1');
        Route::get('/recharge/{orderId}/status', [RechargeController::class, 'status'])->middleware('throttle:30,1');
    });   // <- auth:sanctum group yahan band

});   // <- ForceJson group yahan band
