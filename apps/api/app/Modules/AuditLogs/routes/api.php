<?php

use Illuminate\Support\Facades\Route;
use App\Modules\AuditLogs\Http\Controllers\AuditLogController;

Route::middleware('auth.external')->group(function () {
    Route::get('/', [AuditLogController::class, 'index']);
    Route::get('/employees', [AuditLogController::class, 'employees']);
    Route::get('/export', [AuditLogController::class, 'export']);
});
