<?php

namespace App\Filament\Resources\TaskDetails\Schemas;

use App\Models\Registration;
use App\Models\Schedule;
use App\Models\Task;
use App\Models\TaskDetail;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class TaskDetailForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
            Select::make('schedule_id')
                ->label('Schedule')
                ->options(function (?TaskDetail $record): array {
                    $editingForStudent = $record !== null && Gate::allows('createForStudents', TaskDetail::class);
                    $studentId = $editingForStudent ? $record->user_id : Auth::id();
                    $currentScheduleId = $editingForStudent ? $record->task?->schedule_id : null;
                    $registrations = Registration::query()->where('student_user_id', $studentId)->select('schedule_id');

                    return Schedule::with('subject')
                        ->whereHas('period', fn (Builder $period) => $period->where('default', true))
                        ->where(fn (Builder $schedules) => $schedules
                            ->whereIn('id', $registrations)
                            ->when($currentScheduleId, fn (Builder $query, int $id) => $query->orWhere('id', $id)))
                        ->get()
                        ->mapWithKeys(fn (Schedule $schedule): array => [
                            $schedule->id => ($schedule->subject?->code ?? '—').' — '.($schedule->subject?->name ?? 'Tanpa Nama'),
                        ])
                        ->toArray();
                })
                ->searchable()
                ->required()
                ->reactive() // <-- penting: supaya komponen lain bisa merespons perubahan ini
                    ->afterStateHydrated(function (callable $set, $record) {
                        // saat Edit, set task berdasarkan task detail yang tersimpan
                        if ($record?->task?->schedule_id) {
                            $set('schedule_id', $record->task->schedule_id);
                        }
                    })
                ->afterStateUpdated(
                    fn (callable $set) =>  // reset task saat schedule berubah
                    $set('task_id', null)
                ),
                Select::make('task_id')
                ->label('Task')
                ->options(function (callable $get, ?TaskDetail $record): array {
                    $scheduleId = $get('schedule_id');
                    if (! $scheduleId) {
                        return [];
                    }

                    $currentTaskId = $record !== null && Gate::allows('createForStudents', TaskDetail::class)
                        ? $record->task_id
                        : null;

                    return Task::query()
                        ->where('schedule_id', $scheduleId)
                        ->where(fn (Builder $tasks) => $tasks->where('index', '>', 0)
                            ->when($currentTaskId, fn (Builder $query, int $id) => $query->orWhere('id', $id)))
                        ->orderBy('index')
                        ->pluck('name', 'id')
                        ->toArray();
                })
                ->disabled(fn (callable $get) => blank($get('schedule_id')))
                ->searchable()
                ->required()
                // validasi server-side: task harus milik schedule yang dipilih
                // ->rule(function (callable $get) {
                //     return Rule::exists('tasks', 'id')
                //         ->where('schedule_id', $get('schedule_id'));
                // }),
                ->rules([
                    // 1) Sudah ada: task harus milik schedule yang dipilih
                    fn (callable $get) =>
                        Rule::exists('tasks', 'id')->where('schedule_id', $get('schedule_id')),

                    // 2) Baru: larang duplikat (user_id, task_id)
                    fn (callable $get, ?TaskDetail $record) =>
                        Rule::unique('task_details', 'task_id')
                            ->where(fn ($q) => $q->where('user_id', $get('user_id') ?? $record?->user_id))
                            ->ignore($record?->id), // penting saat Edit agar record sendiri tidak dianggap duplikat
                ])
                ->validationMessages([
                    'exists' => 'Task is invalid for the selected schedule.',
                    'unique' => 'Data has been entered (same combination of User & Task).',
                ]),
                TextInput::make('document_link')->label('Document Link')
                ->required(fn (?TaskDetail $record): bool => $record === null
                    || filled($record->document_link)
                    || ! Gate::allows('createForStudents', TaskDetail::class))
                ->validationMessages([
                    'url' => 'URL Format invalid.',
                ])
                ->rule(function () {
                    return function (string $attribute, $value, \Closure $fail) {
                        $host = strtolower(parse_url($value, PHP_URL_HOST) ?? '');
                        $allowed = ['drive.google.com', 'docs.google.com'];

                        if (! in_array($host, $allowed, true)) {
                            $fail('Should be a google drive link  (drive.google.com / docs.google.com).');
                        }
                    };
                })
                ->helperText('Contoh: https://drive.google.com/file/d/FILE_ID/view'),
                Hidden::make('user_id')
                    ->default(fn () => Auth::id())
                    ->visibleOn('create')
            ]);
    }
}
