<?php

use App\Http\Controllers\Auth\DashboardController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Mt5BridgeController;
use App\Http\Middleware\AuthenticateMt5Bridge;
use App\Http\Middleware\EnsureMemberPin;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

/*
|--------------------------------------------------------------------------
| Public API Routes
|--------------------------------------------------------------------------
| Registration, login and sponsor verification.
*/

Route::post('/verify-sponsor', [
    RegisterController::class,
    'verifySponsor',
]);

Route::post('/register', [
    RegisterController::class,
    'register',
]);

Route::post('/login', [
    LoginController::class,
    'login',
])
    ->middleware('throttle:5,1')
    ->name('login');

/*
|--------------------------------------------------------------------------
| Protected API Routes
|--------------------------------------------------------------------------
| Authentication + read permission + Security PIN.
*/

Route::middleware(['auth:sanctum', 'account.not_blocked'])->group(function () {

    Route::get('/dashboard-counters', [
        DashboardController::class,
        'getCounters',
    ])->middleware([
        CheckAbilities::class.':member:read',
        EnsureMemberPin::class,
    ]);

});

/*
|--------------------------------------------------------------------------
| Financial Operations Temporarily Disabled
|--------------------------------------------------------------------------
| POST /api/p2p-transfer
| POST /api/activate-user
|
| These endpoints will be restored only after:
| - Secure authenticated sender verification
| - Hashed security PIN verification
| - Atomic wallet transactions
| - Financial ledger recording
| - 51-level commission and capping validation
| - Automated security tests
|--------------------------------------------------------------------------
*/

Route::prefix('mt5-bridge')->middleware(['throttle:120,1,mt5-bridge', AuthenticateMt5Bridge::class])->group(function (): void {
    Route::post('/control', [Mt5BridgeController::class, 'control']);
    Route::post('/snapshot', [Mt5BridgeController::class, 'snapshot']);
    Route::post('/failure', [Mt5BridgeController::class, 'failure']);
});
