<?php

use App\Http\Controllers\AssetController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\MaterialController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NotificationPrefsController;
use App\Http\Controllers\OperationController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TelegramLinkController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Controllers\Tenant\EmployeeController;
use App\Http\Controllers\Tenant\InvitationController;
use App\Http\Controllers\Tenant\RoleController;
use App\Http\Controllers\Tenant\TenantController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/dashboard', DashboardController::class)
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

// The webhook of Telegram (spec §15.7): outside of the auth, the secret of
// the header is checked in the controller; the answer is always 200.
Route::post('/telegram/webhook', TelegramWebhookController::class)
    ->name('telegram.webhook');

// Workspace selection is a personal action of the user, it is not gated by permissions.
Route::middleware('auth')->group(function () {
    Route::get('/tenants/create', [TenantController::class, 'create'])->name('tenants.create');
    Route::post('/tenants', [TenantController::class, 'store'])->name('tenants.store');

    Route::get('/tenant/select', [TenantController::class, 'select'])->name('tenant.select');
    Route::post('/tenant/switch/{tenant}', [TenantController::class, 'switch'])->name('tenant.switch');

    // Roles and permissions (spec §6).
    Route::get('/roles', [RoleController::class, 'index'])
        ->middleware('can:roles.list')->name('roles.index');
    Route::post('/roles', [RoleController::class, 'store'])
        ->middleware('can:roles.manage')->name('roles.store');
    Route::post('/roles/{role}/copy', [RoleController::class, 'copy'])
        ->middleware('can:roles.manage')->name('roles.copy');
    Route::patch('/roles/{role}', [RoleController::class, 'update'])
        ->middleware('can:roles.manage')->name('roles.update');
    Route::delete('/roles/{role}', [RoleController::class, 'destroy'])
        ->middleware('can:roles.manage')->name('roles.destroy');

    // Employees (spec §6.5).
    Route::get('/employees', [EmployeeController::class, 'index'])
        ->middleware('can:users.manage')->name('employees.index');
    Route::patch('/employees/{membership}', [EmployeeController::class, 'update'])
        ->middleware('can:users.manage')->name('employees.update');

    Route::post('/tenant/invitations', [InvitationController::class, 'store'])
        ->middleware('can:users.manage')->name('tenant.invitations.store');

    // Workspace settings (spec §8.7): the calculation, the terminology and
    // the custom field definitions — the whole screen needs settings.manage.
    Route::get('/settings', [SettingsController::class, 'edit'])
        ->middleware('can:settings.manage')->name('settings.edit');
    Route::patch('/settings', [SettingsController::class, 'update'])
        ->middleware('can:settings.manage')->name('settings.update');
    Route::patch('/settings/terminology', [SettingsController::class, 'updateTerminology'])
        ->middleware('can:settings.manage')->name('settings.terminology');
    Route::post('/settings/fields', [SettingsController::class, 'storeField'])
        ->middleware('can:settings.manage')->name('settings.fields.store');
    Route::patch('/settings/fields/{field}', [SettingsController::class, 'updateField'])
        ->middleware('can:settings.manage')->name('settings.fields.update');
    Route::delete('/settings/fields/{field}', [SettingsController::class, 'destroyField'])
        ->middleware('can:settings.manage')->name('settings.fields.destroy');

    // Clients (spec §4.2, §6.3).
    Route::get('/clients', [ClientController::class, 'index'])
        ->middleware('can:clients.view')->name('clients.index');
    Route::post('/clients', [ClientController::class, 'store'])
        ->middleware('can:clients.edit')->name('clients.store');
    Route::patch('/clients/{client}', [ClientController::class, 'update'])
        ->middleware('can:clients.edit')->name('clients.update');
    Route::delete('/clients/{client}', [ClientController::class, 'destroy'])
        ->middleware('can:clients.edit')->name('clients.destroy');

    // Assets of service (spec §4.2): the rights of the client area — the
    // asset is a part of the client record (DECISIONS).
    Route::get('/assets', [AssetController::class, 'index'])
        ->middleware('can:clients.view')->name('assets.index');
    Route::post('/assets', [AssetController::class, 'store'])
        ->middleware('can:clients.edit')->name('assets.store');
    Route::patch('/assets/{asset}', [AssetController::class, 'update'])
        ->middleware('can:clients.edit')->name('assets.update');
    Route::delete('/assets/{asset}', [AssetController::class, 'destroy'])
        ->middleware('can:clients.edit')->name('assets.destroy');

    // Materials (spec §4.2, §6.3).
    Route::get('/materials', [MaterialController::class, 'index'])
        ->middleware('can:stock.view')->name('materials.index');
    Route::post('/materials', [MaterialController::class, 'store'])
        ->middleware('can:stock.edit')->name('materials.store');
    // The nomenclature import (spec §9, 11.2): the right of the editor of
    // materials — the import creates the same records.
    Route::post('/materials/import', [MaterialController::class, 'import'])
        ->middleware('can:stock.edit')->name('materials.import');
    Route::patch('/materials/{material}', [MaterialController::class, 'update'])
        ->middleware('can:stock.edit')->name('materials.update');
    Route::delete('/materials/{material}', [MaterialController::class, 'destroy'])
        ->middleware('can:stock.edit')->name('materials.destroy');

    // Stock: balances, incoming deliveries, manual movements (spec §8.3).
    Route::get('/stock', [StockController::class, 'index'])
        ->middleware('can:stock.view')->name('stock.index');
    Route::post('/stock/receive', [StockController::class, 'receive'])
        ->middleware('can:stock.receive')->name('stock.receive');
    Route::post('/stock/adjust', [StockController::class, 'manualAdjust'])
        ->middleware('can:stock.edit')->name('stock.adjust');

    // Operations of the tech card (spec §4.2, addendum №1 §1, §6.3).
    Route::get('/operations', [OperationController::class, 'index'])
        ->middleware('can:operations.view')->name('operations.index');
    Route::post('/operations', [OperationController::class, 'store'])
        ->middleware('can:operations.edit')->name('operations.store');
    Route::patch('/operations/{operation}', [OperationController::class, 'update'])
        ->middleware('can:operations.edit')->name('operations.update');
    Route::delete('/operations/{operation}', [OperationController::class, 'destroy'])
        ->middleware('can:operations.edit')->name('operations.destroy');

    // Products and services with the tech card (spec §4.2, §8.2).
    Route::post('/products/calculate', [ProductController::class, 'calculate'])
        ->middleware('can:products.view')->name('products.calculate');
    Route::get('/products', [ProductController::class, 'index'])
        ->middleware('can:products.view')->name('products.index');
    Route::post('/products', [ProductController::class, 'store'])
        ->middleware('can:products.edit')->name('products.store');
    Route::patch('/products/{product}', [ProductController::class, 'update'])
        ->middleware('can:products.edit')->name('products.update');
    Route::delete('/products/{product}', [ProductController::class, 'destroy'])
        ->middleware('can:products.edit')->name('products.destroy');

    // Orders with statuses (spec §4.3, §8.1). The list is not gated by `can:` —
    // the 'own' scope of orders.view filters it in the controller.
    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
    Route::post('/orders', [OrderController::class, 'store'])
        ->middleware('can:orders.create')->name('orders.store');
    Route::get('/orders/{order}', [OrderController::class, 'show'])
        ->middleware('can:orders.view,order')->name('orders.show');
    Route::patch('/orders/{order}', [OrderController::class, 'update'])
        ->middleware('can:orders.edit,order')->name('orders.update');
    Route::delete('/orders/{order}', [OrderController::class, 'destroy'])
        ->middleware('can:orders.delete')->name('orders.destroy');
    Route::post('/orders/{order}/status', [OrderController::class, 'changeStatus'])
        ->middleware('can:orders.change_status,order')->name('orders.status');

    // The plan and the fact of the cost (addendum №1 §2.3): the plan is
    // rebuilt by the current prices until the write-off, the fact rows are
    // corrected by hand with orders.edit_fact.
    Route::post('/orders/{order}/recalc-plan', [OrderController::class, 'recalcPlan'])
        ->middleware('can:orders.edit,order')->name('orders.recalc_plan');
    Route::patch('/orders/{order}/facts/{fact}', [OrderController::class, 'updateFact'])
        ->middleware('can:orders.edit_fact')->name('orders.facts.update');

    // Documents: the list, the preview, the PDF and the stub of sending
    // (spec §8.5). The list is not gated by `can:` — the 'own' scope of
    // documents.view filters it in the controller. The template routes go
    // first so {document} does not swallow «templates».
    Route::get('/documents/templates', [DocumentController::class, 'templates'])
        ->middleware('can:documents.view')->name('documents.templates.index');
    Route::post('/documents/templates', [DocumentController::class, 'storeTemplate'])
        ->middleware('can:documents.generate')->name('documents.templates.store');
    Route::patch('/documents/templates/{template}', [DocumentController::class, 'updateTemplate'])
        ->middleware('can:documents.generate')->name('documents.templates.update');
    Route::delete('/documents/templates/{template}', [DocumentController::class, 'destroyTemplate'])
        ->middleware('can:documents.generate')->name('documents.templates.destroy');

    Route::get('/documents', [DocumentController::class, 'index'])->name('documents.index');
    Route::get('/documents/{document}', [DocumentController::class, 'show'])
        ->middleware('can:documents.view,document')->name('documents.show');
    Route::get('/documents/{document}/pdf', [DocumentController::class, 'pdf'])
        ->middleware('can:documents.view,document')->name('documents.pdf');
    Route::post('/documents/{document}/send', [DocumentController::class, 'send'])
        ->middleware('can:documents.send')->name('documents.send');
    Route::delete('/documents/{document}', [DocumentController::class, 'destroy'])
        ->middleware('can:documents.view,document')->name('documents.destroy');
    Route::post('/orders/{order}/documents', [DocumentController::class, 'store'])
        ->middleware(['can:orders.view,order', 'can:documents.generate'])->name('orders.documents.store');

    // The profit report (spec §8.5, criterion 11.9). A financial screen: the
    // whole report requires finance.reports (spec §6.3), 403 without it.
    Route::get('/reports', [ReportController::class, 'index'])
        ->middleware('can:finance.reports')->name('reports.index');

    // Tasks of executors: take and complete (spec §8.1, §6.3). The list is not
    // gated by `can:` — the 'own' scope filters it in the controller.
    Route::get('/tasks', [TaskController::class, 'index'])->name('tasks.index');
    Route::post('/tasks', [TaskController::class, 'store'])
        ->middleware('can:tasks.assign')->name('tasks.store');
    Route::post('/tasks/{task}/take', [TaskController::class, 'take'])->name('tasks.take');
    Route::post('/tasks/{task}/complete', [TaskController::class, 'complete'])
        ->middleware('can:tasks.complete,task')->name('tasks.complete');
    Route::post('/tasks/{task}/assign', [TaskController::class, 'assign'])
        ->middleware('can:tasks.assign')->name('tasks.assign');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // The personal cabinet (spec §15.4, §15.5): the linking of the bot and
    // the subscriptions. The profile of the user — without a workspace right;
    // the modes belong to the active workspace.
    Route::post('/telegram/link', [TelegramLinkController::class, 'store'])->name('telegram.link');
    Route::delete('/telegram/link', [TelegramLinkController::class, 'destroy'])->name('telegram.unlink');

    Route::get('/notification-prefs', [NotificationPrefsController::class, 'index'])->name('notification-prefs.index');
    Route::patch('/notification-prefs', [NotificationPrefsController::class, 'update'])->name('notification-prefs.update');

    // The journal of the notifications (spec §15.7): why a message did not
    // come. The whole workspace — for the administrators, otherwise the own
    // records.
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');

    // The tariff (spec §10): the owner switches it by hand until the
    // question of the payment is solved (open question 14.5).
    Route::patch('/settings/tariff', [SettingsController::class, 'updateTariff'])
        ->middleware('can:settings.manage')->name('settings.tariff');
});

Route::get('/invite/{membership}/accept', [InvitationController::class, 'show'])
    ->middleware('signed')
    ->name('invitation.accept');

Route::post('/invite/{membership}/accept', [InvitationController::class, 'accept'])
    ->middleware('signed')
    ->name('invitation.accept.store');

require __DIR__.'/auth.php';
