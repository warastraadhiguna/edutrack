<?php

namespace App\Services;

use App\Models\CpmkPlan;
use App\Models\User;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class CpmkExportService
{
    public function download(User $user, CpmkPlan $plan, CpmkGradingService $grading): BinaryFileResponse
    {
        abort_unless($grading->canReview($user, $plan), 403);
        $path = tempnam(sys_get_temp_dir(), 'edutrack-cpmk-');
        if ($path === false) {
            throw new RuntimeException('Tidak dapat membuat berkas rekap CPMK.');
        }

        try {
            $writer = new Writer;
            $writer->openToFile($path);
            $writer->getCurrentSheet()->setName('Nilai CPMK');
            $writer->addRow(Row::fromValues([
                'NIM / Email', 'Nama', ...array_column($plan->outcomes, 'code'), 'Nilai Akhir', 'Status',
            ], (new Style)->setFontBold()));

            foreach ($grading->recap($plan) as $row) {
                $writer->addRow(Row::fromValues([
                    RegistrationExportService::shortEmail($row['student']->email),
                    $row['student']->name,
                    ...array_values(array_column($row['outcomes'], 'combined')),
                    $row['final'],
                    match (true) {
                        $row['final'] === null => 'Belum lengkap',
                        $plan->finalized_at !== null => 'Final',
                        default => 'Draft',
                    },
                ]));
            }

            $writer->close();
            $response = response()->download($path, "nilai-cpmk-jadwal-{$plan->schedule_id}.xlsx");
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');

            return $response->deleteFileAfterSend();
        } catch (Throwable $exception) {
            unlink($path);

            throw $exception;
        }
    }
}
