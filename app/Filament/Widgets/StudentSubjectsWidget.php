<?php

namespace App\Filament\Widgets;

use App\Models\Registration;
use App\Models\Task;
use App\Services\CpmkGradingService;
use Filament\Actions\Action;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class StudentSubjectsWidget extends TableWidget
{
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return Auth::user()?->role_id === 3;
    }

    public static function getStudentSubjectsQuery(): Builder
    {
        return Registration::query()
            ->with([
                'schedule' => fn ($schedule) => $schedule->withExists('cpmkPlan'),
                'schedule.subject',
                'schedule.period',
            ])
            ->where('student_user_id', Auth::id())
            ->latest('id');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(static::getStudentSubjectsQuery())
            ->heading('Matakuliah Diambil')
            ->description('Daftar matakuliah yang Anda ambil.')
            ->paginated(false)
            ->recordUrl(null)
            ->columns([
                TextColumn::make('no')
                    ->label('No')
                    ->rowIndex(),
                TextColumn::make('schedule.subject.name')
                    ->label('Nama Subject')
                    ->formatStateUsing(fn (?string $state): string => $state ?: '-'),
                TextColumn::make('schedule.rps_url')
                    ->label('RPS')
                    ->placeholder('-')
                    ->formatStateUsing(fn (): string => 'Buka RPS')
                    ->url(fn (Registration $record): ?string => $record->schedule?->rps_url)
                    ->openUrlInNewTab()
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->color('primary'),
                TextColumn::make('drive_location')
                    ->label('Folder')
                    ->formatStateUsing(fn (?string $state): string => filled($state) ? 'Open Folder' : '-')
                    ->url(fn (Registration $record): ?string => $record->drive_location)
                    ->openUrlInNewTab()
                    ->icon(Heroicon::OutlinedFolderOpen)
                    ->color('primary'),
                TextColumn::make('schedule.period.name')
                    ->label('Periode')
                    ->formatStateUsing(fn (?string $state): string => $state ?: '-'),
                TextColumn::make('grade')
                    ->label('Grade')
                    ->formatStateUsing(fn (?string $state): string => filled($state) ? strtoupper($state) : '-'),
            ])
            ->recordActions([
                Action::make('viewCpmk')
                    ->label('Rincian CPMK')
                    ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                    ->authorize(fn (Registration $record): bool => self::ownsRegistration($record))
                    ->visible(fn (Registration $record): bool => (bool) $record->schedule?->cpmk_plan_exists)
                    ->modalHeading(fn (Registration $record): string => 'Rincian CPMK · '.($record->schedule?->subject?->name ?? 'Mata kuliah'))
                    ->modalWidth(Width::ThreeExtraLarge)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup')
                    ->modalContent(function (Registration $record) {
                        abort_unless(self::ownsRegistration($record), 403);
                        $plan = $record->schedule?->cpmkPlan;
                        abort_if($plan === null, 404);

                        $recap = app(CpmkGradingService::class)
                            ->recap($plan, includeTaskPreview: true, studentId: (int) Auth::id())
                            ->first();
                        abort_if($recap === null, 404);

                        return view('filament.widgets.student-cpmk-details', [
                            'recap' => $recap,
                            'outcomes' => $plan->outcomes,
                            'tasks' => Task::query()->where('schedule_id', $plan->schedule_id)->pluck('name', 'id'),
                            'grade' => $record->grade,
                            'period' => $record->schedule?->period?->name,
                            'finalized' => $plan->finalized_at !== null,
                        ]);
                    }),
            ]);
    }

    private static function ownsRegistration(Registration $record): bool
    {
        return static::canView() && (int) $record->student_user_id === (int) Auth::id();
    }
}
