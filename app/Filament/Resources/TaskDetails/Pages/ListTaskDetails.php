<?php

namespace App\Filament\Resources\TaskDetails\Pages;

use App\Filament\Resources\TaskDetails\TaskDetailResource;
use App\Models\Schedule;
use App\Models\TaskDetail;
use App\Models\User;
use App\Services\BatchTaskDetailService;
use App\Services\BatchTaskScoreService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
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
                    ...$this->taskFields($batch, clearStudents: true),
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
            $this->importScoresAction($batch, app(BatchTaskScoreService::class)),
        ];
    }

    private function importScoresAction(BatchTaskDetailService $batch, BatchTaskScoreService $import): Action
    {
        return Action::make('importScores')
            ->label('Impor Nilai Tugas')
            ->icon(Heroicon::OutlinedClipboardDocumentList)
            ->authorize(fn (): bool => Gate::allows('createForStudents', TaskDetail::class))
            ->modalHeading('Impor Nilai Tugas')
            ->modalSubmitActionLabel('Simpan nilai')
            ->modifyWizardUsing(fn (Wizard $wizard): Wizard => $wizard
                ->key('task-score-import')
                ->nextAction(fn (Action $action): Action => $action->label('Lihat pratinjau')))
            ->steps([
                Step::make('Data nilai')->schema([
                    ...$this->taskFields($batch),
                    Select::make('scale')
                        ->label('Skala nilai sumber')
                        ->options([
                            10 => '0–10 (9,0 menjadi 90)',
                            100 => '0–100 (90 tetap 90)',
                        ])
                        ->required(),
                    Textarea::make('score_rows')
                        ->label('Tempel kolom NIM dan nilai')
                        ->helperText('Salin dua kolom dari Excel, dengan atau tanpa judul kolom. Desimal bisa ditulis 8,8 atau 8.8.')
                        ->placeholder("NIM\tCPMK1\n672025001\t9,0\n672025002\t8,8")
                        ->rows(8)
                        ->maxLength(50000)
                        ->required(),
                    Toggle::make('create_missing')
                        ->label('Buat detail untuk mahasiswa yang belum punya pengumpulan')
                        ->helperText('Detail baru tercatat sebagai pengumpulan tanpa tautan dokumen.')
                        ->default(false),
                ]),
                Step::make('Pratinjau')->schema([
                    View::make('filament.tasks.score-import-preview')
                        ->viewData(function (Get $get) use ($import): array {
                            $data = [
                                'schedule_id' => $get('schedule_id'),
                                'task_id' => $get('task_id'),
                                'scale' => $get('scale'),
                                'score_rows' => $get('score_rows'),
                                'create_missing' => $get('create_missing'),
                            ];

                            if (blank($data['task_id']) || blank($data['scale']) || blank($data['score_rows'])) {
                                return ['rows' => [], 'issues' => []];
                            }

                            try {
                                return ['rows' => $import->preview(auth()->user(), $data), 'issues' => []];
                            } catch (ValidationException $exception) {
                                return ['rows' => [], 'issues' => $exception->validator->errors()->all()];
                            }
                        }),
                ]),
            ])
            ->action(function (array $data, Action $action) use ($import): void {
                try {
                    $result = $import->import(auth()->user(), $data);
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title('Impor nilai belum disimpan')
                        ->body(implode("\n", array_slice($exception->validator->errors()->all(), 0, 5)))
                        ->danger()
                        ->send();

                    $action->halt();

                    return;
                }

                Notification::make()
                    ->title('Impor nilai selesai')
                    ->body("{$result['updated']} diperbarui, {$result['created']} dibuat, {$result['unchanged']} sudah sama, {$result['skipped']} dilewati.")
                    ->success()
                    ->send();
            });
    }

    private function taskFields(BatchTaskDetailService $batch, bool $clearStudents = false): array
    {
        return [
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
                ->afterStateUpdated(function (Set $set) use ($clearStudents): void {
                    $set('task_id', null);
                    if ($clearStudents) {
                        $set('student_ids', []);
                    }
                }),
            Select::make('task_id')
                ->label('Tugas')
                ->options(fn (Get $get) => filled($get('schedule_id'))
                    ? $batch->tasks((int) $get('schedule_id'))->orderBy('index')->orderBy('name')->pluck('name', 'id')
                    : [])
                ->disabled(fn (Get $get): bool => blank($get('schedule_id')))
                ->searchable()
                ->required(),
        ];
    }
}
