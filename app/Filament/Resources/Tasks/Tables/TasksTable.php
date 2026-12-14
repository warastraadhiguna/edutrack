<?php

namespace App\Filament\Resources\Tasks\Tables;

use App\Filament\Pages\CpmkGrading;
use App\Models\Schedule;
use App\Models\Subject;
use App\Models\Task;
use App\Models\TaskDetail;
use App\Services\BatchTaskDetailService;
use App\Services\TaskSubmissionService;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class TasksTable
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
        return $table
            ->persistFiltersInSession()
            ->persistSearchInSession()
            ->persistSortInSession()
            ->recordUrl(fn ($record) => null)
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->label('Name'),
                TextColumn::make('subject_note')
                    ->label('Subject')
                    ->state(fn ($record): array => [
                        $record->schedule?->subject?->name ?? '-',
                        $record->schedule?->note ?? '-',
                    ])
                    ->listWithLineBreaks()
                    ->wrap(),
                TextColumn::make('cpmk_codes')
                    ->label('CPMK')
                    ->state(fn (Task $record): array => $record->schedule?->cpmkPlan?->codesForTask($record->id) ?? [])
                    ->badge()
                    ->listWithLineBreaks()
                    ->placeholder('Belum ditautkan')
                    ->url(fn (Task $record, mixed $state): ?string => filled($state)
                        ? CpmkGrading::getUrl(['schedule' => $record->schedule_id])
                        : null),
                TextColumn::make('submission_progress')
                    ->label('Submitted')
                    ->state(fn ($record): string => sprintf(
                        '%d / %d',
                        $record->task_details_count ?? 0,
                        $record->schedule?->registrations_count ?? 0,
                    ))
                    ->color('primary')
                    ->tooltip('View submitted and not submitted students')
                    ->action(
                        Action::make('viewSubmissions')
                            ->modalHeading(fn (Task $record): string => 'Submissions: '.$record->name)
                            ->modalWidth(Width::FourExtraLarge)
                            ->modalSubmitAction(false)
                            ->modalCancelActionLabel('Close')
                            ->registerModalActions([
                                Action::make('createDetailWithoutLink')
                                    ->label('Buat Detail Tanpa Tautan')
                                    ->size('sm')
                                    ->authorize(fn (): bool => Gate::allows('createForStudents', TaskDetail::class))
                                    ->action(function (Task $record, array $arguments, $livewire): void {
                                        try {
                                            $result = app(BatchTaskDetailService::class)->create(auth()->user(), [
                                                'schedule_id' => $record->schedule_id,
                                                'task_id' => $record->id,
                                                'student_ids' => [$arguments['student_id'] ?? null],
                                            ]);
                                        } catch (ValidationException $exception) {
                                            Notification::make()
                                                ->title('Detail tugas belum dibuat')
                                                ->body($exception->validator->errors()->first())
                                                ->danger()
                                                ->send();

                                            return;
                                        }

                                        $livewire->flushCachedTableRecords();

                                        Notification::make()
                                            ->title($result['created'] ? 'Detail tugas dibuat' : 'Detail tugas sudah ada')
                                            ->success()
                                            ->send();
                                    }),
                            ])
                            ->modalContent(fn (Task $record, Action $action) => view(
                                'filament.tasks.submission-status',
                                [
                                    ...app(TaskSubmissionService::class)->students($record),
                                    'createDetailAction' => $action->getModalAction('createDetailWithoutLink'),
                                ],
                            ))
                            ->visible(fn (): bool => in_array(Auth::user()?->role?->name, ['superadmin', 'admin'], true))
                    ),
                TextInputColumn::make('percentage')
                    ->label('Percentage')
                    ->alignRight()
                    ->rules(['required', 'numeric', 'min:0', 'max:100'])
                    ->extraAttributes(['class' => 'task-inline-input task-inline-input-percentage'])
                    ->extraInputAttributes([
                        'type' => 'number',
                        'step' => '1',
                        'min' => '0',
                        'max' => '100',
                        'style' => 'width: 5rem; min-width: 5rem;',
                    ])
                    ->disabled(fn () => ! in_array(Auth::user()?->role?->name, ['superadmin', 'admin'], true))
                    ->summarize(
                        Sum::make('percentage_total')
                            ->label('Total')
                            ->visible(fn ($livewire): bool => filled(
                                $livewire->getTableFilterState('subject_id')['value'] ?? null
                            ))
                    )
                    ->sortable(),
                TextInputColumn::make('index')
                    ->label('Indeks')
                    ->alignRight()
                    ->rules(['required', 'integer', 'min:0'])
                    ->extraAttributes(['class' => 'task-inline-input task-inline-input-index'])
                    ->extraInputAttributes([
                        'type' => 'number',
                        'step' => '1',
                        'min' => '0',
                        'style' => 'width: 4.5rem; min-width: 4.5rem;',
                    ])
                    ->disabled(fn () => ! in_array(Auth::user()?->role?->name, ['superadmin', 'admin'], true))
                    ->sortable(),
                TextColumn::make('user.name')->label('User'),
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
                    ->visible(fn () => in_array(Auth::user()?->role?->name, ['superadmin', 'admin'], true)),
            ])
            ->recordActions([
                EditAction::make()
                    ->visible(fn () => in_array(Auth::user()?->role?->name, ['superadmin', 'admin'], true)),
                DeleteAction::make()
                    ->visible(fn () => in_array(Auth::user()?->role?->name, ['superadmin', 'admin'], true)),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->visible(fn () => in_array(Auth::user()?->role?->name, ['superadmin', 'admin'], true)),
                ]),
            ]);
    }
}
