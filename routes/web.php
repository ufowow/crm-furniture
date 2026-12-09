<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Tenant\InvitationController;
use App\Http\Controllers\Tenant\TenantController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/dashboard', DashboardController::class)
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

// TODO (stage 2): restrict these routes by membership permissions.
Route::middleware('auth')->group(function () {
    Route::get('/tenants/create', [TenantController::class, 'create'])->name('tenants.create');
    Route::post('/tenants', [TenantController::class, 'store'])->name('tenants.store');

    Route::get('/tenant/select', [TenantController::class, 'select'])->name('tenant.select');
    Route::post('/tenant/switch/{tenant}', [TenantController::class, 'switch'])->name('tenant.switch');

    Route::post('/tenant/invitations', [InvitationController::class, 'store'])->name('tenant.invitations.store');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

Route::get('/invite/{membership}/accept', [InvitationController::class, 'show'])
    ->middleware('signed')
    ->name('invitation.accept');

Route::post('/invite/{membership}/accept', [InvitationController::class, 'accept'])
    ->middleware('signed')
    ->name('invitation.accept.store');

require __DIR__.'/auth.php';
