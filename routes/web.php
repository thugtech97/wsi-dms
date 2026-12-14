<?php

use App\Http\Controllers\ApiClientController;
use App\Http\Controllers\AuditTrailController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\DocumentFormFieldController;
use App\Http\Controllers\DocumentTypeController;
use App\Http\Controllers\FolderController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route('login');
});

/*
 * Where a scanned code resolves. The code images encode the bare tracking
 * number, so this is reached by a scanner typing that number in and by QR
 * labels printed while the images encoded this URL. Public on purpose — a
 * signed-out reader gets a page about the document, not a login wall.
 */
Route::get('/d/{code}', [DocumentController::class, 'resolve'])
    ->where('code', '.*')
    ->name('documents.resolve');

Route::middleware(['auth', 'verified'])->group(function () {
    // Touched by the idle-logout timer so an active page keeps its server session.
    Route::get('/session/ping', fn () => response()->noContent())->name('session.ping');

    // Dashboard (admins; an Office Admin sees their office)
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Documents
    Route::get('/documents/search', [DocumentController::class, 'search'])->name('documents.search');
    Route::get('/documents/next-number', [DocumentController::class, 'nextNumber'])->name('documents.next-number');
    Route::get('/documents/check-number', [DocumentController::class, 'checkNumber'])->name('documents.check-number');
    Route::get('/documents', [DocumentController::class, 'index'])->name('documents.index');
    Route::post('/documents', [DocumentController::class, 'store'])->name('documents.store');
    Route::post('/documents/{document}/scan', [DocumentController::class, 'recordScan'])->name('documents.scan');
    Route::put('/documents/{document}', [DocumentController::class, 'update'])->name('documents.update');
    Route::delete('/documents/{document}', [DocumentController::class, 'destroy'])->name('documents.destroy');

    // Document Types
    Route::get('/document-types', [DocumentTypeController::class, 'index'])->name('document-types.index');
    Route::post('/document-types', [DocumentTypeController::class, 'store'])->name('document-types.store');
    Route::put('/document-types/{documentType}', [DocumentTypeController::class, 'update'])->name('document-types.update');
    Route::delete('/document-types/{documentType}', [DocumentTypeController::class, 'destroy'])->name('document-types.destroy');

    // Folders, shown as Offices (Super Admin; an Office Admin may edit their own)
    Route::get('/folders', [FolderController::class, 'index'])->name('folders.index');
    Route::post('/folders', [FolderController::class, 'store'])->name('folders.store');
    Route::put('/folders/{folder}', [FolderController::class, 'update'])->name('folders.update');
    Route::delete('/folders/{folder}', [FolderController::class, 'destroy'])->name('folders.destroy');

    // Users (admins; an Office Admin manages their office's accounts)
    Route::get('/users', [UserController::class, 'index'])->name('users.index');
    Route::post('/users', [UserController::class, 'store'])->name('users.store');
    Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
    Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
    Route::put('/users/{user}/role', [UserController::class, 'updateRole'])->name('users.update-role');
    Route::post('/roles', [UserController::class, 'storeRole'])->name('roles.store');
    Route::delete('/roles/{role}', [UserController::class, 'destroyRole'])->name('roles.destroy');

    // Audit Trail (admins, scoped to the office for an Office Admin)
    Route::get('/audit-trail', [AuditTrailController::class, 'index'])->name('audit-trail.index');

    // Reports (admins, scoped to the office for an Office Admin)
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/print/user-activity', [ReportController::class, 'printUserActivity'])->name('reports.print.user-activity');
    Route::get('/reports/print/document-list', [ReportController::class, 'printDocumentList'])->name('reports.print.document-list');

    // Settings (Super Admin; an Office Admin gets the Document Types and Offices tabs)
    Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
    Route::post('/settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::post('/settings/reset', [SettingsController::class, 'reset'])->name('settings.reset');
    Route::post('/settings/numbering/reset', [SettingsController::class, 'resetSequence'])->name('settings.numbering.reset');
    Route::post('/settings/backup', [SettingsController::class, 'backup'])->name('settings.backup');

    // Document form builder (Super Admin only)
    Route::post('/settings/document-fields', [DocumentFormFieldController::class, 'store'])->name('document-fields.store');
    Route::post('/settings/document-fields/reorder', [DocumentFormFieldController::class, 'reorder'])->name('document-fields.reorder');
    Route::put('/settings/document-fields/{documentFormField}', [DocumentFormFieldController::class, 'update'])->name('document-fields.update');
    Route::post('/settings/document-fields/{documentFormField}/toggle', [DocumentFormFieldController::class, 'toggle'])->name('document-fields.toggle');
    Route::delete('/settings/document-fields/{documentFormField}', [DocumentFormFieldController::class, 'destroy'])->name('document-fields.destroy');

    // API applications (Super Admin only)
    Route::get('/api-clients', [ApiClientController::class, 'index'])->name('api-clients.index');
    Route::post('/api-clients', [ApiClientController::class, 'store'])->name('api-clients.store');
    Route::put('/api-clients/{apiClient}', [ApiClientController::class, 'update'])->name('api-clients.update');
    Route::post('/api-clients/{apiClient}/regenerate', [ApiClientController::class, 'regenerateToken'])->name('api-clients.regenerate');
    Route::post('/api-clients/{apiClient}/toggle', [ApiClientController::class, 'toggle'])->name('api-clients.toggle');
    Route::delete('/api-clients/{apiClient}', [ApiClientController::class, 'destroy'])->name('api-clients.destroy');

    // Notifications
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/mark-read', [NotificationController::class, 'markRead'])->name('notifications.mark-read');
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllRead'])->name('notifications.mark-all-read');

    // Profile
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__ . '/auth.php';
