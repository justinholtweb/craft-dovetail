<?php

declare(strict_types=1);

use CraftCms\Cms\Http\Middleware\RequireAdmin;
use Illuminate\Support\Facades\Route;
use JustinHoltWeb\Dovetail\Http\Controllers\CodeController;
use JustinHoltWeb\Dovetail\Http\Controllers\ContractController;
use JustinHoltWeb\Dovetail\Http\Controllers\HistoryController;

// The group already applies web, auth and can:accessCp, under the CP trigger. Every Dovetail
// screen is admin-only (publishing reshapes tables), but none needs allowAdminChanges: the
// contract lives in Dovetail's own tables, not project config.

Route::middleware([RequireAdmin::class, 'can:accessPlugin-dovetail'])->prefix('dovetail')->group(function (): void {
    Route::get('', [ContractController::class, 'index']);
    Route::post('publish', [ContractController::class, 'publish']);
    Route::post('resync', [ContractController::class, 'resync']);
    Route::get('contract.json', [ContractController::class, 'download']);

    Route::get('code', [CodeController::class, 'index']);
    Route::get('code/{language}', [CodeController::class, 'index'])->where('language', '[a-z0-9-]+');
    Route::get('code/{language}/download', [CodeController::class, 'download'])->where('language', '[a-z0-9-]+');

    Route::get('history', [HistoryController::class, 'index']);
    Route::get('history/{id}', [HistoryController::class, 'detail'])->whereNumber('id');
});
