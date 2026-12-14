<?php

namespace App\Filament\Resources\TaskDetails\Pages;

use App\Filament\Resources\TaskDetails\TaskDetailResource;
use App\Models\Schedule;
use App\Models\Task;
use App\Models\TaskDetail;
use App\Models\User;
use App\Services\BatchTaskDetailService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ListTaskDetails extends ListRecords
{
    protected static string $resource = TaskDetailResource::class;

    protected function getHeaderActions(): array
    {
        $batch = app(BatchTaskDetailService::class);

        return [
            CreateAction::make()->hidden(fn (): bool => Gate::allows('createForStudents', TaskDetail::class)),
            Action::make('createForStudents')
                ->label('Buat untuk Mahasiswa')
                ->icon(Heroicon::OutlinedUserPlus)
                ->authorize(fn (): bool => Gate::allows('createForStudents', TaskDetail::class))
                ->modalHeading('Buat Detail Tugas untuk Mahasiswa')
                ->modalDescription('Pilih satu atau beberapa mahasiswa. Pengumpulan yang sudah tercatat akan dilewati.')
                ->modalSubmitActionLabel('Buat detail tugas')
                ->schema([
                    Select::make('schedule_id')
                        ->label('Mata kuliah')
                        ->options(fn () => $batch->activeSchedules()->with('subject')->get()
                            ->mapWithKeys(function (Schedule $schedule): array {
                                $label = trim($schedule->subject?->code.' '.$schedule->subject?->name) ?: 'Jadwal '.$schedule->id;

                                return [$schedule->id => filled($schedule->note) ? $label.' — '.$schedule->note : $label];
                            }))
                        ->searchable()
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (Set $set): void {
                            $set('task_id', null);
                            $set('student_ids', []);
                        }),
                    Select::make('task_id')
                        ->label('Tugas')
                        ->options(fn (Get $get) => filled($get('schedule_id'))
                            ? Task::query()->where('schedule_id', $get('schedule_id'))->orderBy('index')->orderBy('name')->pluck('name', 'id')
                            : [])
                        ->disabled(fn (Get $get): bool => blank($get('schedule_id')))
                        ->searchable()
                        ->required(),
                    CheckboxList::make('student_ids')
                        ->label('Mahasiswa')
                        ->options(fn (Get $get) => filled($get('schedule_id'))
                            ? $batch->students((int) $get('schedule_id'))->orderBy('name')->get(['id', 'name', 'email'])
                                ->mapWithKeys(fn (User $student): array => [$student->id => "{$student->name} ({$student->email})"])
                            : [])
                        ->disabled(fn (Get $get): bool => blank($get('schedule_id')))
                        ->searchable()
                        ->bulkToggleable()
                        ->columns(2)
                        ->required(),
                    TextInput::make('document_link')
                        ->label('Tautan dokumen bersama')
                        ->helperText('Opsional. Kosongkan jika ingin mencatat pengumpulan yang dilakukan di luar Edutrack.')
                        ->url()
                        ->maxLength(250),
                ])
                ->action(function (array $data, Action $action) use ($batch): void {
                    try {
                        $result = $batch->create(auth()->user(), $data);
                    } catch (ValidationException $exception) {
                        Notification::make()
                            ->title('Detail tugas belum dibuat')
                            ->body($exception->validator->errors()->first())
                            ->danger()
                            ->send();

                        $action->halt();

                        return;
                    }

                    Notification::make()
                        ->title('Pencatatan detail tugas selesai')
                        ->body("{$result['created']} dibuat, {$result['skipped']} sudah ada.")
                        ->success()
                        ->send();
                }),
        ];
    }
}
