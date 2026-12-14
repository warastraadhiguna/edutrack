<?php

namespace App\Http\Controllers;

use App\Services\DatabaseBackupService;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class DownloadDatabaseBackup extends Controller
{
    public function __invoke(DatabaseBackupService $backup): BinaryFileResponse|RedirectResponse
    {
        try {
            return $backup->download();
        } catch (Throwable $exception) {
            report($exception);

            return to_route('filament.admin.pages.dashboard')
                ->with('database-backup-error', 'Backup database gagal dibuat. Periksa konfigurasi database dan coba lagi.');
        }
    }
}
