<?php

namespace App\Filament\Pages;

use App\Models\CpmkPlan;
use App\Models\Schedule;
use App\Models\Task;
use App\Models\TaskDetail;
use App\Models\User;
use App\Services\CpmkExportService;
use App\Services\CpmkGradingService;
use App\Services\CpmkPboTemplate;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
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

    public static function canAccess(): bool
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return false;
        }

        $grading = app(CpmkGradingService::class);

        return $grading->isSuperadmin($user) || $grading->schedules($user)->exists();
    }

    #[Computed]
    public function schedule(): ?Schedule
    {
        if ($this->scheduleId === null) {
            return null;
        }

        return app(CpmkGradingService::class)->schedules(auth()->user())
            ->with(['cpmkPlan', 'subject', 'period'])
            ->findOrFail($this->scheduleId);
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
                foreach ($grading->editableComponents(auth()->user(), $plan) as $component) {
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
                ->visible(fn (): bool => $this->scheduleId !== null && $grading->isSuperadmin(auth()->user()))
                ->fillForm(function (): array {
                    $schedule = $this->schedule;
                    $plan = $schedule?->cpmkPlan;

                    return [
                        'lecturer_id' => $plan?->lecturer_id,
                        'assistant_id' => $plan?->assistant_id,
                        'outcomes' => $plan?->outcomes ?? ($schedule ? app(CpmkPboTemplate::class)->outcomes($schedule) : []),
                    ];
                })
                ->schema(fn (): array => $this->configurationSchema())
                ->action(function (array $data) use ($grading): void {
                    $schedule = $this->schedule;
                    abort_if($schedule === null, 404);
                    $grading->configure(auth()->user(), $schedule, $data);
                    unset($this->schedule);
                    $this->updatedStudentId();
                    Notification::make()->title('Pengaturan CPMK disimpan')->success()->send();
                }),
            Action::make('finalize')
                ->label('Finalisasi')
                ->visible(fn (): bool => $this->canReviewPlan($grading) && ! $this->schedule->cpmkPlan->finalized_at)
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
                ->visible(fn (): bool => $this->canReviewPlan($grading))
                ->action(fn () => app(CpmkExportService::class)->download(auth()->user(), $this->currentPlan(), $grading)),
            Action::make('copyTaskScores')
                ->label('Salin skor tugas')
                ->visible(fn (): bool => $this->studentId !== null && $this->canReviewPlan($grading) && ! $this->schedule->cpmkPlan->finalized_at)
                ->requiresConfirmation()
                ->modalDescription('Gunakan jika skor tugas lama sudah berskala 0–100. Skor di atas nol dari asesmen dengan satu tugas disalin ke kolom dosen yang kosong. Periksa hasilnya sebelum menyimpan.')
                ->action(fn () => $this->fillFromTaskScores($grading)),
        ];
    }

    private function fillFromTaskScores(CpmkGradingService $grading): void
    {
        $plan = $this->currentPlan();
        abort_unless($grading->canReview(auth()->user(), $plan) && ! $plan->finalized_at, 403);
        abort_if($this->studentId === null, 404);
        $grading->students($plan)->findOrFail($this->studentId);

        $scores = TaskDetail::query()->where('user_id', $this->studentId)
            ->whereIn('task_id', Task::query()->select('id')->where('schedule_id', $plan->schedule_id))
            ->where('score', '>', 0)->where('score', '<=', 100)->pluck('score', 'task_id');
        $saved = $plan->scores()->where('student_user_id', $this->studentId)->pluck('lecturer_score', 'assessment_key');
        $copied = 0;

        foreach ($plan->outcomes as $outcome) {
            foreach ($outcome['assessments'] as $assessment) {
                $key = $assessment['key'];
                if ($assessment['lecturer_weight'] <= 0 || count($assessment['task_ids']) !== 1
                    || filled($this->grades[$key]['lecturer'] ?? null) || $saved->get($key) !== null) {
                    continue;
                }

                $score = $scores->get($assessment['task_ids'][0]);
                if ($score !== null) {
                    $this->grades[$key]['lecturer'] = round((float) $score, 2);
                    $copied++;
                }
            }
        }

        Notification::make()
            ->title($copied ? "{$copied} skor disalin ke formulir" : 'Tidak ada skor tugas yang dapat disalin')
            ->send();
    }

    private function configurationSchema(): array
    {
        $schedule = $this->schedule;
        abort_if($schedule === null, 404);
        $plan = $schedule->cpmkPlan;
        $users = User::query()->orderBy('name')->get(['id', 'name', 'email'])
            ->mapWithKeys(fn (User $user): array => [$user->id => "{$user->name} ({$user->email})"]);
        $fields = [
            Select::make('lecturer_id')->label('Dosen')->options($users)->searchable(),
            Select::make('assistant_id')->label('Asisten')->options($users)->searchable(),
        ];

        if ($plan?->finalized_at || $plan?->scores()->exists()) {
            return $fields;
        }

        $tasks = Task::query()->where('schedule_id', $schedule->id)->orderBy('id')->pluck('name', 'id');
        $fields[] = Repeater::make('outcomes')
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
                        TextInput::make('name')->label('Nama asesmen')->required()->maxLength(150),
                        Select::make('task_ids')->label('Tugas terkait')->options($tasks)->multiple()->searchable(),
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

        return $fields;
    }

    protected function getViewData(): array
    {
        $user = auth()->user();
        $grading = app(CpmkGradingService::class);
        $plan = $this->schedule?->cpmkPlan;
        $canReview = $plan !== null && $grading->canReview($user, $plan);
        $reviewScores = $canReview && $this->studentId !== null
            ? $plan->scores()->where('student_user_id', $this->studentId)->pluck('assistant_score', 'assessment_key')
            : collect();

        return [
            'schedules' => $grading->schedules($user)->with(['subject', 'period'])->latest('id')->get(),
            'plan' => $plan,
            'students' => $plan ? $grading->students($plan)->get(['id', 'name', 'email']) : collect(),
            'tasks' => $plan ? Task::query()->where('schedule_id', $plan->schedule_id)->pluck('name', 'id') : collect(),
            'components' => $plan ? $grading->editableComponents($user, $plan) : [],
            'canReview' => $canReview,
            'reviewScores' => $reviewScores,
            'recap' => $canReview ? $grading->recap($plan) : collect(),
        ];
    }

    private function currentPlan(): CpmkPlan
    {
        $plan = $this->schedule?->cpmkPlan;
        abort_if($plan === null, 404);

        return $plan;
    }

    private function canReviewPlan(CpmkGradingService $grading): bool
    {
        $plan = $this->schedule?->cpmkPlan;

        return $plan !== null && $grading->canReview(auth()->user(), $plan);
    }
}
