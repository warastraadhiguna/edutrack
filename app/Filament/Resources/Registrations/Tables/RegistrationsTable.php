<?php

namespace App\Filament\Resources\Registrations\Tables;

use App\Filament\Resources\Registrations\Pages\ListRegistrations;
use App\Filament\Resources\Registrations\RegistrationResource;
use App\Models\Registration;
use App\Models\Schedule;
use App\Models\Subject;
use App\Models\Task;
use App\Models\TaskDetail;
use App\Models\User;
use App\Services\RegistrationDriveService;
use App\Services\RegistrationExportService;
use App\Services\RegistrationGradeService;
use App\Support\GradeReference;
use App\Support\TaskScore;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Throwable;

class RegistrationsTable
{
    /**
     * @return array<int, string>
     */
    public static function getSubjectOptions(): array
    {
        return Subject::query()
            ->whereIn(
                'id',
                Schedule::query()
                    ->select('subject_id')
                    ->whereHas('period', fn (Builder $query) => $query->where('default', true))
            )
            ->orderBy('name')
            ->pluck('name', 'id')
            ->toArray();
    }

    public static function configure(Table $table): Table
    {
        $grades = app(RegistrationGradeService::class);

        return $table
            ->persistFiltersInSession()
            ->persistSearchInSession()
            ->persistSortInSession()
            ->defaultSort(fn (Builder $query): Builder => self::orderByStudentEmail($query))
            ->recordUrl(fn ($record) => null)
            ->columns([
                TextColumn::make('student_email')
                    ->label('Student')
                    ->state(fn ($record): array => [
                        $record->studentUser?->name ?? '-',
                        RegistrationExportService::shortEmail($record->studentUser?->email),
                    ])
                    ->listWithLineBreaks()
                    ->wrap()
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->whereHas('studentUser', function (Builder $q) use ($search) {
                            $q->where('name', 'like', "%{$search}%")
                                ->orWhere('email', 'like', "%{$search}%");
                        });
                    })
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return self::orderByStudentEmail($query, $direction);
                    }),
                TextColumn::make('subject_note')
                    ->label('Subject')
                    ->state(fn ($record): array => [
                        $record->schedule?->subject?->name ?? '-',
                        $record->schedule?->note ?? '-',
                    ])
                    ->listWithLineBreaks()
                    ->wrap(),
                TextColumn::make('drive_location')
                    ->label('Google Drive')
                    ->formatStateUsing(fn (?string $state): string => filled($state) ? 'Open folder' : '-')
                    ->url(fn ($record): ?string => $record->drive_location)
                    ->openUrlInNewTab()
                    ->icon(Heroicon::OutlinedFolderOpen)
                    ->color('primary'),
                TextColumn::make('user.name')->label('User'),
                TextColumn::make('task_progress')
                    ->label('Submited Task')
                    ->state(function ($record) {
                        $studentId = $record->student_user_id;
                        $scheduleId = $record->schedule_id;

                        $totalTasks = Task::query()
                            ->where('schedule_id', $scheduleId)
                            ->count();

                        $filled = TaskDetail::query()
                            ->where('user_id', $studentId)
                            ->whereHas('task', fn ($q) => $q->where('schedule_id', $scheduleId))
                            ->count();

                        return "{$filled} / {$totalTasks}";
                    }),
                TextColumn::make('total_score')
                    ->label('Total Score')
                    ->alignRight()
                    ->state(fn (Registration $record): float => $grades->taskTotal($record)),
                TextInputColumn::make('grade')
                    ->label('Grade')
                    ->alignCenter()
                    ->rules([
                        'nullable',
                        'regex:'.GradeReference::LETTER_PATTERN,
                    ])
                    ->extraInputAttributes([
                        'style' => 'text-transform: uppercase',
                        'oninput' => 'this.value = this.value.toUpperCase().trim()',
                    ])
                    ->disabled(fn () => Auth::user()?->role?->name !== 'superadmin')
                    ->sortable(),
            ])
            ->headerActions([
                Action::make('applyGradeReferenceToFiltered')
                    ->label('Grade dari Acuan untuk Hasil Filter')
                    ->icon(Heroicon::OutlinedCalculator)
                    ->authorize(fn (): bool => Auth::user()?->role?->name === 'superadmin')
                    ->requiresConfirmation()
                    ->modalHeading('Beri Grade untuk Semua Hasil Filter')
                    ->modalDescription(function (ListRegistrations $livewire) use ($grades): string {
                        $counts = $grades->previewBulk($livewire->getFilteredTableQuery());

                        return 'Semua halaman dalam hasil filter dan pencarian akan diproses dengan acuan jadwal masing-masing. '
                            ."{$counts['updated']} grade akan disimpan, termasuk {$counts['overwritten']} grade lama yang akan diganti. "
                            ."{$counts['unchanged']} sudah sesuai dan {$counts['skipped']} tanpa nilai angka yang dapat dipakai akan dilewati.";
                    })
                    ->modalSubmitActionLabel('Simpan grade hasil filter')
                    ->action(function (ListRegistrations $livewire) use ($grades): void {
                        $counts = $grades->applyBulk(auth()->user(), $livewire->getFilteredTableQuery());
                        $livewire->flushCachedTableRecords();

                        Notification::make()
                            ->title('Penilaian hasil filter selesai')
                            ->body("{$counts['updated']} disimpan, {$counts['unchanged']} sudah sesuai, {$counts['skipped']} dilewati.")
                            ->success()
                            ->send();
                    }),
                Action::make('createDrive')
                    ->label('Create Drive')
                    ->icon(Heroicon::OutlinedFolderPlus)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Create Student Drive Folders')
                    ->modalDescription('Create one folder for every registration in the selected subject and save each folder link.')
                    ->modalSubmitActionLabel('Create folders')
                    ->action(function ($livewire, Action $action): void {
                        $subjectId = $livewire->getTableFilterState('subject_id')['value'] ?? null;

                        if (blank($subjectId)) {
                            $action->halt();

                            return;
                        }

                        try {
                            $result = app(RegistrationDriveService::class)->createFolders((int) $subjectId);
                        } catch (Throwable $exception) {
                            Notification::make()
                                ->title('Drive folders were not completed')
                                ->body($exception->getMessage())
                                ->danger()
                                ->persistent()
                                ->send();

                            $action->halt();

                            return;
                        }

                        Notification::make()
                            ->title('Drive folders completed')
                            ->body("{$result['created']} created, {$result['linked']} existing folders linked, and {$result['skipped']} registrations skipped.")
                            ->success()
                            ->send();
                    })
                    ->visible(fn ($livewire): bool => Auth::user()?->role?->name === 'superadmin'
                        && filled($livewire->getTableFilterState('subject_id')['value'] ?? null)),
                ActionGroup::make([
                    Action::make('exportPdf')
                        ->label('Export PDF')
                        ->icon(Heroicon::OutlinedDocumentArrowDown)
                        ->action(fn ($livewire) => app(RegistrationExportService::class)
                            ->downloadPdf($livewire->getTableQueryForExport())),
                    Action::make('exportExcel')
                        ->label('Export Excel')
                        ->icon(Heroicon::OutlinedTableCells)
                        ->action(fn ($livewire) => app(RegistrationExportService::class)
                            ->downloadExcel($livewire->getTableQueryForExport())),
                ])
                    ->label('Export')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->visible(fn () => Auth::user()?->role?->name === 'superadmin'),
            ])
            ->filters([
                SelectFilter::make('subject_id')
                    ->label('Subject')
                    ->options(fn () => self::getSubjectOptions())
                    ->searchable()
                    ->preload()
                    ->query(function (Builder $query, array $data): Builder {
                        $subjectId = $data['value'] ?? null;

                        return $query->when($subjectId, function (Builder $q) use ($subjectId) {
                            $q->whereHas('schedule', function (Builder $qq) use ($subjectId) {
                                $qq->where('subject_id', $subjectId);
                            });
                        });
                    })
                    ->visible(fn () => Auth::user()?->role?->name === 'superadmin'),
                SelectFilter::make('grade_status')
                    ->label('Penilaian')
                    ->options([
                        'not_graded' => 'Belum dinilai',
                        'graded' => 'Sudah dinilai',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;

                        return $query
                            ->when($value === 'not_graded', fn (Builder $q) => $q->whereNull('grade'))
                            ->when($value === 'graded', fn (Builder $q) => $q->whereNotNull('grade'));
                    })
                    ->visible(fn () => Auth::user()?->role?->name === 'superadmin'),
            ])
            ->recordActions([
                Action::make('applyGradeReference')
                    ->label('Grade dari Acuan')
                    ->icon(Heroicon::OutlinedCalculator)
                    ->authorize(fn (Registration $record): bool => RegistrationResource::canEdit($record))
                    ->modalHeading('Beri Grade dari Acuan')
                    ->modalSubmitActionLabel('Simpan grade')
                    ->fillForm(fn (Registration $record): array => [
                        'numeric_score' => TaskScore::format($grades->suggestedScore($record)),
                    ])
                    ->schema([
                        TextInput::make('numeric_score')
                            ->label('Nilai angka')
                            ->inputMode('decimal')
                            ->placeholder('Contoh: 84,9')
                            ->helperText('Nilai awal diambil dari nilai akhir CPMK yang sudah final atau Total Score jika tersedia. Kamu bisa memasukkan nilai dari sumber lain.')
                            ->required()
                            ->live(onBlur: true)
                            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (TaskScore::parse($value) === null) {
                                    $fail('Masukkan nilai antara 0 dan 100.');
                                }
                            }),
                        TextEntry::make('suggested_grade')
                            ->label(fn (Registration $record): string => filled($record->schedule?->grade_reference)
                                ? 'Grade berdasarkan acuan jadwal'
                                : 'Grade berdasarkan acuan bawaan')
                            ->state(function (Get $get, Registration $record) use ($grades): ?string {
                                $score = TaskScore::parse($get('numeric_score'));

                                return $score === null ? null : $grades->letter($score, $record->schedule);
                            })
                            ->badge()
                            ->placeholder('—'),
                    ])
                    ->action(function (Registration $record, array $data) use ($grades): void {
                        $grade = $grades->letter(TaskScore::parse($data['numeric_score']), $record->schedule);
                        $record->update(['grade' => $grade]);

                        Notification::make()->title("Grade {$grade} disimpan")->success()->send();
                    }),
                EditAction::make()
                    ->visible(fn () => Auth::user()?->role?->name === 'superadmin'),
                DeleteAction::make()
                    ->visible(fn () => Auth::user()?->role?->name === 'superadmin'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->visible(fn () => Auth::user()?->role?->name === 'superadmin'),
                ]),
            ]);
    }

    public static function orderByStudentEmail(Builder $query, string $direction = 'asc'): Builder
    {
        return $query->orderBy(
            User::query()
                ->select('email')
                ->whereColumn('users.id', 'registrations.student_user_id'),
            $direction,
        );
    }
}
