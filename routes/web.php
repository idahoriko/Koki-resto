<?php

use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\Staff\HomeController;
use App\Http\Controllers\Staff\PairingController;
use App\Http\Controllers\Staff\PurchaseRequestController;
use App\Http\Controllers\Staff\ReceiptController;
use App\Http\Controllers\Staff\SessionController;
use App\Http\Controllers\Staff\StockCountController;
use App\Http\Controllers\Staff\WasteController;
use App\Http\Controllers\SubmissionController;
use App\Http\Middleware\EnsureStaffSignedIn;
use App\Http\Middleware\ResolveStaffDevice;
use Illuminate\Support\Facades\Route;

// Back office starts at today's overview of every outlet (layout D); staff devices open /staf.
Route::redirect('/', '/dashboard')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::post('input/{submission}/kirim-ulang', [DashboardController::class, 'retry'])->name('submissions.retry');
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';

Route::middleware(['auth'])->group(function () {
    Route::get('submissions', [SubmissionController::class, 'index'])->name('submissions.index');
    Route::post('submissions', [SubmissionController::class, 'store'])->name('submissions.store');
});

Route::middleware(['auth'])->group(function () {
    Route::get('perangkat', [DeviceController::class, 'index'])->name('devices.index');
    Route::post('perangkat', [DeviceController::class, 'store'])->name('devices.store');
    Route::post('perangkat/{device}/kode', [DeviceController::class, 'pairingCode'])->name('devices.code');
    Route::delete('perangkat/{device}', [DeviceController::class, 'destroy'])->name('devices.destroy');
});

// Staff screens on registered outlet phones and tablets. Identity comes from the device cookie + PIN, not a user account.
Route::prefix('staf')->name('staf.')->group(function () {
    Route::get('pasang', [PairingController::class, 'show'])->name('pair');
    Route::post('pasang', [PairingController::class, 'store'])->middleware('throttle:5,1')->name('pair.store');
    // A device that kept inputs without signal past the session lifetime gets a fresh session and CSRF token here.
    Route::get('sinyal', fn () => response()->noContent())->name('signal');

    Route::middleware(ResolveStaffDevice::class)->group(function () {
        Route::get('/', [SessionController::class, 'create'])->name('login');
        Route::post('masuk', [SessionController::class, 'store'])->middleware('throttle:30,1')->name('login.store');
        Route::post('keluar', [SessionController::class, 'destroy'])->name('logout');

        Route::middleware(EnsureStaffSignedIn::class)->group(function () {
            Route::get('beranda', HomeController::class)->name('home');
            Route::get('waste', [WasteController::class, 'create'])->name('waste.create');
            Route::post('waste', [WasteController::class, 'store'])->name('waste.store');
            Route::get('hitung', [StockCountController::class, 'create'])->name('count.create');
            Route::post('hitung', [StockCountController::class, 'store'])->name('count.store');
            Route::get('minta', [PurchaseRequestController::class, 'create'])->name('request.create');
            Route::post('minta', [PurchaseRequestController::class, 'store'])->name('request.store');
            Route::get('terima', [ReceiptController::class, 'index'])->name('receipts.index');
            Route::get('terima/{receipt}', [ReceiptController::class, 'show'])->whereNumber('receipt')->name('receipts.show');
            Route::post('terima/{receipt}', [ReceiptController::class, 'store'])->whereNumber('receipt')->name('receipts.store');
        });
    });
});

Route::middleware(['auth'])->group(function () {
    Route::get('persetujuan', [ApprovalController::class, 'index'])->name('approvals.index');
    Route::post('persetujuan/{submission}/setujui', [ApprovalController::class, 'approve'])->name('approvals.approve');
    Route::post('persetujuan/{submission}/tolak', [ApprovalController::class, 'reject'])->name('approvals.reject');
    Route::get('persetujuan/{submission}/foto', [ApprovalController::class, 'photo'])->name('approvals.photo');
});
