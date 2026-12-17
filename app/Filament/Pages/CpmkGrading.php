<?php

namespace App\Filament\Pages;

use App\Models\CpmkPlan;
use App\Models\Schedule;
use App\Models\Task;
use App\Models\User;
use App\Services\CpmkExportService;
use App\Services\CpmkGradingService;
use App\Services\CpmkPboTemplate;
use App\Services\CpmkTaskMapping;
use App\Services\RegistrationGradeService;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

class CpmkGrading extends Page
{
    protected static ?string $slug = 'nilai-cpmk';

    protected static ?string $title = 'Nilai CPMK';

    protected static \BackedEnum|string|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static \UnitEnum|string|null $navigationGroup = 'Semester Plan';

    protected string $view = 'filament.pages.cpmk-grading';

    public ?int $scheduleId = null;

    public ?int $studentId = null;

    public array $grades = [];

    public function mount(): void
    {
        $this->scheduleId = filter_var(request()->query('schedule'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]) ?: null;
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return false;
        }

        return app(CpmkGradingService::class)->canGrade($user);
    }

    #[Computed]
    public function schedule(): ?Schedule
    {
        if ($this->scheduleId === null) {
            return null;
        }

        return app(CpmkGradingService::class)->schedules(auth()->user())
            ->with(['cpmkPlan', 'subject', 'period'])
            ->find($this->scheduleId);
    }

    public function updatedScheduleId(): void
    {
        unset($this->schedule);
        $this->reset('studentId', 'grades');
        $this->resetValidation();
    }

    public function updatedStudentId(): void
    {
        $this->reset('grades');
        $this->resetValidation();
        $plan = $this->schedule?->cpmkPlan;

        if ($plan === null || $this->studentId === null) {
            return;
        }

        $grading = app(CpmkGradingService::class);
        $grading->students($plan)->findOrFail($this->studentId);
        $scores = $plan->scores()->where('student_user_id', $this->studentId)->get()->keyBy('assessment_key');

        foreach ($plan->outcomes as $outcome) {
            foreach ($outcome['assessments'] as $assessment) {
                foreach (CpmkGradingService::COMPONENTS as $component) {
                    if ($assessment[$component.'_weight'] > 0) {
                        $this->grades[$assessment['key']][$component] = $scores->get($assessment['key'])?->{$component.'_score'};
                    }
                }
            }
        }
    }

    public function saveGrades(CpmkGradingService $grading): void
    {
        abort_if($this->studentId === null, 404);
        $plan = $this->currentPlan();

        try {
            $grading->saveScores(auth()->user(), $plan, $this->studentId, $this->grades);
        } catch (ValidationException $exception) {
            $this->addError('grading', $exception->errors()['grading'][0] ?? 'Nilai harus antara 0 dan 100 dengan maksimal dua angka desimal.');

            return;
        }

        $this->resetValidation();
        Notification::make()->title('Nilai CPMK disimpan')->success()->send();
    }

    protected function getHeaderActions(): array
    {
        $grading = app(CpmkGradingService::class);

        return [
            Action::make('configure')
                ->label('Atur CPMK')
                ->visible(fn (): bool => $grading->isSuperadmin(auth()->user())
                    && $this->schedule !== null
                    && $grading->configurationIsEditable($this->schedule->cpmkPlan))
                ->fillForm(function (): array {
                    $schedule = $this->schedule;
                    $plan = $schedule?->cpmkPlan;

                    return [
                        'outcomes' => $plan?->outcomesForEditing()
                            ?? ($schedule ? app(CpmkPboTemplate::class)->outcomes($schedule) : []),
                    ];
                })
                ->schema(fn (): array => $this->configurationSchema())
                ->action(function (array $data) use ($grading): void {
                    $schedule = $this->schedule;
                    abort_if($schedule === null, 404);
                    try {
                        $grading->configure(auth()->user(), $schedule, $data);
                    } catch (ValidationException $exception) {
                        $path = $this->getMountedActionSchema()->getStatePath();
                        $errors = collect($exception->errors())
                            ->mapWithKeys(fn (array $messages, string $field): array => ["{$path}.{$field}" => $messages]);

                        throw ValidationException::withMessages($errors->all());
                    }
                    unset($this->schedule);
                    $this->updatedStudentId();
                    Notification::make()->title('Pengaturan CPMK disimpan')->success()->send();
                }),
            Action::make('finalize')
                ->label('Finalisasi')
                ->visible(fn (): bool => $this->schedule?->cpmkPlan !== null && ! $this->schedule->cpmkPlan->finalized_at)
                ->requiresConfirmation()
                ->modalDescription('Nilai dikunci setelah finalisasi. Superadmin dapat membukanya kembali.')
                ->action(function () use ($grading): void {
                    $this->resetValidation();
                    $grading->finalize(auth()->user(), $this->currentPlan());
                    unset($this->schedule);
                    Notification::make()->title('Nilai difinalkan')->success()->send();
                }),
            Action::make('reopen')
                ->label('Buka kembali')
                ->visible(fn (): bool => $grading->isSuperadmin(auth()->user()) && (bool) $this->schedule?->cpmkPlan?->finalized_at)
                ->requiresConfirmation()
                ->action(function () use ($grading): void {
                    $grading->reopen(auth()->user(), $this->currentPlan());
                    unset($this->schedule);
                }),
            Action::make('export')
                ->label('Unduh Excel')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->visible(fn (): bool => $this->schedule?->cpmkPlan !== null)
                ->action(fn () => app(CpmkExportService::class)->download(auth()->user(), $this->currentPlan(), $grading)),
            Action::make('copyTaskScores')
                ->label('Salin skor tugas')
                ->visible(fn (): bool => $this->studentId !== null
                    && $this->schedule?->cpmkPlan !== null
                    && ! $this->schedule->cpmkPlan->finalized_at)
                ->requiresConfirmation()
                ->modalDescription('Gunakan untuk skor tugas berskala 0–100. Untuk beberapa tugas, Edutrack menghitung rata-rata berbobot. Periksa isian Dosen sebelum menyimpan.')
                ->action(fn () => $this->fillFromTaskScores($grading)),
            Action::make('copyClassTaskScores')
                ->label('Salin Skor Tugas Satu Kelas')
                ->icon(Heroicon::OutlinedClipboardDocumentList)
                ->visible(fn (): bool => $this->schedule?->cpmkPlan !== null && ! $this->schedule->cpmkPlan->finalized_at)
                ->modalHeading('Salin Skor Tugas ke CPMK')
                ->modalDescription('Hanya kolom kosong yang diisi. Untuk poin berbobot, Edutrack menjumlahkan poin tiap komponen lalu mengubahnya ke skala CPMK 0–100. Pada pemetaan lama, tugas bernama Asistensi, Asisten, Asdos, atau Praktikum dipisahkan hanya jika total bobotnya cocok dengan bobot Asisten dan Dosen.')
                ->modalSubmitActionLabel('Salin skor')
                ->fillForm(function (): array {
                    $plan = $this->currentPlan();
                    $mapping = app(CpmkTaskMapping::class);
                    $components = array_values(array_filter(
                        CpmkGradingService::COMPONENTS,
                        fn (string $component): bool => $mapping->sources($plan, $component, 'points', allowSharedLegacy: false)->isNotEmpty(),
                    ));

                    return [
                        'component' => count($components) === 2 ? 'both' : ($components[0] ?? null),
                        'mode' => $components === [] ? 'score' : 'points',
                    ];
                })
                ->schema([
                    Select::make('component')
                        ->label('Komponen tujuan')
                        ->options(['lecturer' => 'Dosen', 'assistant' => 'Asisten', 'both' => 'Dosen dan Asisten'])
                        ->required(),
                    Select::make('mode')
                        ->label('Format skor tugas')
                        ->options([
                            'score' => 'Nilai 0–100 per tugas',
                            'points' => 'Poin berbobot, misalnya 8,8 dari 9',
                        ])
                        ->helperText('Untuk beberapa tugas, jumlah persentase tugas harus sama dengan bobot komponen.')
                        ->default('score')
                        ->required(),
                ])
                ->action(function (array $data) use ($grading): void {
                    $copied = $grading->copyMappedTaskScores(auth()->user(), $this->currentPlan(), $data['component'], $data['mode']);
                    $this->updatedStudentId();

                    Notification::make()
                        ->title($copied ? "{$copied} nilai CPMK diisi" : 'Tidak ada skor tugas yang dapat disalin')
                        ->send();
                }),
        ];
    }

    private function fillFromTaskScores(CpmkGradingService $grading): void
    {
        $plan = $this->currentPlan();
        abort_unless($grading->canGrade(auth()->user()) && ! $plan->finalized_at, 403);
        abort_if($this->studentId === null, 404);
        $grading->students($plan)->findOrFail($this->studentId);

        $scores = $grading->mappedTaskScores($plan, 'lecturer', [$this->studentId])->get($this->studentId, collect());
        $saved = $plan->scores()->where('student_user_id', $this->studentId)->pluck('lecturer_score', 'assessment_key');
        $copied = 0;

        foreach ($scores as $key => $score) {
            if (filled($this->grades[$key]['lecturer'] ?? null) || $saved->get($key) !== null) {
                continue;
            }

            $this->grades[$key]['lecturer'] = $score;
            $copied++;
        }

        Notification::make()
            ->title($copied ? "{$copied} skor disalin ke formulir" : 'Tidak ada skor tugas yang dapat disalin')
            ->send();
    }

    private function configurationSchema(): array
    {
        $schedule = $this->schedule;
        abort_if($schedule === null, 404);
        $tasks = Task::query()->where('schedule_id', $schedule->id)->orderBy('id')->get(['id', 'name', 'percentage'])
            ->mapWithKeys(fn (Task $task): array => [$task->id => "{$task->name} ({$task->percentage}%)"]);
        $outcomes = Repeater::make('outcomes')
            ->label('CPMK')
            ->helperText('Gunakan bobot terhadap nilai akhir. Total semua CPMK harus 100%.')
            ->required()
            ->schema([
                TextInput::make('code')->label('Kode CPMK')->required()->maxLength(40),
                TextInput::make('weight')->label('Bobot CPMK (%)')->numeric()->minValue(0.01)->maxValue(100)->required(),
                Repeater::make('assessments')
                    ->label('Asesmen')
                    ->required()
                    ->schema([
                        Hidden::make('key'),
                        TextInput::make('name')->label('Nama asesmen')->required()->maxLength(150),
                        Select::make('task_ids')
                            ->label('Tugas terkait')
                            ->helperText('Pilih tugas asesmen. Untuk tugas yang dibagi antar-CPMK, pilih tugas itu sendiri di tiap asesmen dan isi bagian bobotnya di Dosen atau Asisten. Untuk beberapa tugas dalam satu CPMK, awalan Asistensi, Asisten, Asdos, atau Praktikum dipakai untuk mengelompokkan tugas Asisten jika bobotnya sesuai.')
                            ->options($tasks)->multiple()->searchable(),
                        TextInput::make('lecturer_weight')->label('Bobot dosen (%)')->numeric()->default(0)->minValue(0)->maxValue(100)->required(),
                        TextInput::make('assistant_weight')->label('Bobot asisten (%)')->numeric()->default(0)->minValue(0)->maxValue(100)->required(),
                    ])
                    ->columns(2)
                    ->columnSpanFull()
                    ->itemLabel(fn (array $state): ?string => $state['name'] ?? null)
                    ->collapsible()
                    ->collapsed(),
            ])
            ->columns(2)
            ->itemLabel(fn (array $state): ?string => $state['code'] ?? null)
            ->collapsible();

        return [$outcomes];
    }

    protected function getViewData(): array
    {
        $user = auth()->user();
        $grading = app(CpmkGradingService::class);
        $schedule = $this->schedule;
        $plan = $schedule?->cpmkPlan;
        $registrationGrades = app(RegistrationGradeService::class);
        $recap = $plan ? $grading->recap($plan, includeTaskPreview: true) : collect();

        return [
            'schedules' => $grading->schedules($user)->with(['subject', 'period'])->latest('id')->get(),
            'plan' => $plan,
            'students' => $plan ? $grading->students($plan)->get(['id', 'name', 'email']) : collect(),
            'tasks' => $plan ? Task::query()->where('schedule_id', $plan->schedule_id)->pluck('name', 'id') : collect(),
            'components' => CpmkGradingService::COMPONENTS,
            'canConfigure' => $grading->isSuperadmin($user),
            'recap' => $recap->map(function (array $row) use ($registrationGrades, $schedule): array {
                $emailPrefix = Str::before($row['student']->email ?? '', '@');
                preg_match('/[0-9]+/', $emailPrefix, $matches);
                $row['nim'] = $matches[0] ?? null;
                $row['estimated_grade'] = $row['final'] === null
                    ? null
                    : $registrationGrades->letter($row['final'], $schedule);

                return $row;
            })->sortBy(fn (array $row): array => [$row['nim'] === null, $row['nim']]),
        ];
    }

    private function currentPlan(): CpmkPlan
    {
        $plan = $this->schedule?->cpmkPlan;
        abort_if($plan === null, 404);

        return $plan;
    }
}
