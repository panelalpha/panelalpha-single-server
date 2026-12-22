<?php

use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;
use PanelAlpha\Community\Http\Controllers\BackupKeyController;

// Settings > Backup key. Every action changes the Engine, so a demo panel
// refuses it up front. Only the export holds the key, and it needs the owner's
// password (and 2FA code) in the browser, so no API key or assistant reaches it.
Route::get('/', [BackupKeyController::class, 'show'])->name('community.backup_key.show');
Route::post('/', [BackupKeyController::class, 'enable'])->middleware('refuse-in-demo')->name('community.backup_key.enable');
Route::post('/rotate', [BackupKeyController::class, 'rotate'])->middleware('refuse-in-demo')->name('community.backup_key.rotate');
Route::post('/sync', [BackupKeyController::class, 'sync'])->middleware('refuse-in-demo')->name('community.backup_key.sync');
Route::post('/import', [BackupKeyController::class, 'import'])->middleware('refuse-in-demo')->name('community.backup_key.import');
Route::delete('/keys/{fingerprint}', [BackupKeyController::class, 'forget'])->middleware('refuse-in-demo')->name('community.backup_key.forget');
// Counted on demand, when the removal dialog opens: it lists every project's backups on the Engine.
Route::get('/keys/{fingerprint}/usage', [BackupKeyController::class, 'usage'])->name('community.backup_key.usage');
Route::post('/export', [BackupKeyController::class, 'export'])->middleware([RequirePassword::using(null, (int) config('auth.password_confirm_2fa_seconds')), 'throttle:secrets-reveal'])->name('community.backup_key.export');
