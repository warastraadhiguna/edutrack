<?php

use App\Http\Controllers\DownloadDatabaseBackup;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => to_route('filament.admin.pages.dashboard'));

Route::post('/admin/database-backup', DownloadDatabaseBackup::class)
    ->middleware('can:download-database-backup')
    ->name('admin.database-backup.download');
