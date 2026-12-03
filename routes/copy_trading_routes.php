<?php

use App\Http\Controllers\CopyTradingController as Copy;
use App\Http\Middleware\EnsureMemberPin;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'account.not_blocked', EnsureMemberPin::class])->group(function (): void {
    Route::get('/member/copy-trading', [Copy::class, 'member'])->name('member.copy-trading');
    Route::post('/member/copy-trading/brokers/{broker}/accounts', [Copy::class, 'account'])->whereNumber('broker')->middleware('throttle:5,1')->name('member.copy-trading.account');
    Route::post('/member/copy-trading/accounts/{account}/prepare', [Copy::class, 'prepare'])->whereNumber('account')->middleware('throttle:5,1')->name('member.copy-trading.prepare');
    Route::post('/member/copy-trading/subscriptions/{sub}/connect', [Copy::class, 'connect'])->whereNumber('sub')->middleware('throttle:5,1')->name('member.copy-trading.connect');
    Route::post('/member/copy-trading/subscriptions/{sub}/activate', [Copy::class, 'activate'])->whereNumber('sub')->middleware('throttle:5,1')->name('member.copy-trading.activate');
});
// Risk-reducing member controls remain available when global settings/IB/heartbeat fail.
Route::middleware(['auth', 'throttle:20,1'])->group(function (): void {
    Route::post('/member/copy-trading/subscriptions/{sub}/pause', [Copy::class, 'pause'])->whereNumber('sub')->name('member.copy-trading.pause');
    Route::post('/member/copy-trading/subscriptions/{sub}/stop', [Copy::class, 'stop'])->whereNumber('sub')->name('member.copy-trading.stop');
});
Route::middleware(['auth', 'account.not_blocked', 'admin', 'throttle:30,1'])->group(function (): void {
    Route::post('/admin/copy-trading/masters/{master}/status', [Copy::class, 'masterEnabled'])->whereNumber('master')->name('admin.copy-trading.master-status');
    Route::post('/admin/copy-trading/operations/{operation}/reconcile', [Copy::class, 'reconcile'])->whereNumber('operation')->name('admin.copy-trading.reconcile');
    Route::post('/admin/copy-trading/company', [Copy::class, 'company'])->name('admin.copy-trading.company');
    Route::post('/admin/copy-trading/brokers/{broker}/instruments', [Copy::class, 'instruments'])->whereNumber('broker')->name('admin.copy-trading.instruments');
    Route::get('/admin/copy-trading', [Copy::class, 'admin'])->name('admin.copy-trading');
    Route::post('/admin/copy-trading/controls', [Copy::class, 'controls'])->name('admin.copy-trading.controls');
    Route::post('/admin/copy-trading/brokers', [Copy::class, 'broker'])->name('admin.copy-trading.broker.create');
    Route::post('/admin/copy-trading/brokers/{id}', [Copy::class, 'broker'])->whereNumber('id')->name('admin.copy-trading.broker');
    Route::post('/admin/copy-trading/brokers/{broker}/masters', [Copy::class, 'master'])->whereNumber('broker')->name('admin.copy-trading.master');
    Route::post('/admin/copy-trading/accounts/{account}/evidence', [Copy::class, 'evidence'])->whereNumber('account')->name('admin.copy-trading.evidence');
    Route::post('/admin/copy-trading/evidence/{evidence}/review', [Copy::class, 'review'])->whereNumber('evidence')->name('admin.copy-trading.review');
    Route::post('/admin/copy-trading/accounts/{account}/sandbox-heartbeat', [Copy::class, 'heartbeat'])->whereNumber('account')->name('admin.copy-trading.heartbeat');
    Route::post('/admin/copy-trading/masters/{master}/sandbox-signal', [Copy::class, 'signal'])->whereNumber('master')->name('admin.copy-trading.signal');
});
