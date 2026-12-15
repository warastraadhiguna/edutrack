<?php

namespace App\Services;

use App\Models\CpmkPlan;
use App\Models\Registration;
use App\Models\Schedule;
use App\Models\TaskDetail;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CpmkGradingService
{
    public const COMPONENTS = ['lecturer', 'assistant'];

    public function __construct(private readonly CpmkTaskMapping $taskMapping) {}

    public function schedules(User $user): Builder
    {
        abort_unless($this->canGrade($user), 403);

        return Schedule::query()
            ->whereHas('period', fn (Builder $period) => $period->where('default', true));
    }

    public function isSuperadmin(User $user): bool
    {
        return $user->role?->name === 'superadmin';
    }

    public function canGrade(User $user): bool
    {
        return in_array($user->role?->name, ['admin', 'superadmin'], true);
    }

    public function students(CpmkPlan $plan): Builder
    {
        return User::query()
            ->whereIn('id', Registration::query()->select('student_user_id')->where('schedule_id', $plan->schedule_id))
            ->orderBy('name')->orderBy('id');
    }

    public function configure(User $user, Schedule $schedule, array $input): void
    {
        abort_unless($this->isSuperadmin($user), 403);

        DB::transaction(function () use ($schedule, $input): void {
            $schedule = Schedule::query()->lockForUpdate()->findOrFail($schedule->id);
            $plan = $schedule->cpmkPlan()->lockForUpdate()->first();

            $plan ??= $schedule->cpmkPlan()->make();
            abort_unless($this->configurationIsEditable($plan), 403);
            $plan->outcomes = $this->validateOutcomes($schedule, $input, $plan->outcomes ?? []);
            $plan->save();
        }, 3);
    }

    public function configurationIsEditable(?CpmkPlan $plan): bool
    {
        return $plan === null || (! $plan->finalized_at && ! $plan->scores()->exists());
    }

    private function validateOutcomes(Schedule $schedule, array $input, array $previousOutcomes): array
    {
        $weight = ['required', 'numeric', 'decimal:0,2', 'between:0,100'];
        $taskId = ['integer', Rule::exists('tasks', 'id')->where('schedule_id', $schedule->id)];
        $data = Validator::make($input, [
            'outcomes' => ['required', 'array', 'max:30'],
            'outcomes.*.code' => ['required', 'string', 'max:40', 'alpha_dash:ascii', 'distinct:ignore_case'],
            'outcomes.*.weight' => [...$weight, 'gt:0'],
            'outcomes.*.assessments' => ['required', 'array', 'max:50'],
            'outcomes.*.assessments.*.key' => ['nullable', 'uuid'],
            'outcomes.*.assessments.*.name' => ['required', 'string', 'max:150'],
            'outcomes.*.assessments.*.lecturer_weight' => $weight,
            'outcomes.*.assessments.*.assistant_weight' => $weight,
            'outcomes.*.assessments.*.task_ids' => ['nullable', 'array'],
            'outcomes.*.assessments.*.task_ids.*' => $taskId,
            'outcomes.*.assessments.*.lecturer_task_ids' => ['nullable', 'array'],
            'outcomes.*.assessments.*.lecturer_task_ids.*' => $taskId,
            'outcomes.*.assessments.*.assistant_task_ids' => ['nullable', 'array'],
            'outcomes.*.assessments.*.assistant_task_ids.*' => $taskId,
        ])->validate();

        $previousAssessments = collect($previousOutcomes)->pluck('assessments')->flatten(1)->keyBy('key');
        $total = 0;
        $outcomes = [];

        foreach ($data['outcomes'] as $outcome) {
            $code = strtoupper($outcome['code']);
            $target = $this->weightUnits($outcome['weight']);
            $allocation = 0;
            $assessments = [];

            foreach ($outcome['assessments'] as $assessment) {
                $lecturer = $this->weightUnits($assessment['lecturer_weight']);
                $assistant = $this->weightUnits($assessment['assistant_weight']);

                if ($lecturer + $assistant === 0) {
                    throw ValidationException::withMessages(['outcomes' => "Asesmen {$assessment['name']} harus memiliki bobot."]);
                }

                $taskIds = array_values(array_unique(array_map('intval', $assessment['task_ids'] ?? [])));
                $previous = $previousAssessments->get($assessment['key'] ?? '');
                $lecturerTasks = $this->componentTaskIds($assessment, $previous, 'lecturer', $taskIds, $lecturer);
                $assistantTasks = $this->componentTaskIds($assessment, $previous, 'assistant', $taskIds, $assistant);
                if (array_intersect($lecturerTasks, $assistantTasks) !== []) {
                    throw ValidationException::withMessages(['outcomes' => "Pilih tugas yang berbeda untuk Dosen dan Asisten pada {$assessment['name']}."]);
                }
                if (($lecturer === 0 && $lecturerTasks !== []) || ($assistant === 0 && $assistantTasks !== [])) {
                    throw ValidationException::withMessages(['outcomes' => "Tugas pada {$assessment['name']} harus ditautkan ke komponen yang memiliki bobot."]);
                }

                $allocation += $lecturer + $assistant;
                $assessments[] = [
                    'key' => (string) Str::uuid(),
                    'name' => $assessment['name'],
                    'lecturer_weight' => $lecturer / 100,
                    'assistant_weight' => $assistant / 100,
                    'task_ids' => $taskIds,
                    'lecturer_task_ids' => $lecturerTasks,
                    'assistant_task_ids' => $assistantTasks,
                ];
            }

            if ($allocation !== $target) {
                throw ValidationException::withMessages(['outcomes' => "Jumlah bobot dosen dan asisten pada {$code} harus sama dengan bobot CPMK."]);
            }

            $total += $target;
            $outcomes[] = ['code' => $code, 'weight' => $target / 100, 'assessments' => $assessments];
        }

        if ($total !== 10000) {
            throw ValidationException::withMessages(['outcomes' => 'Total bobot semua CPMK harus 100%.']);
        }

        $this->taskMapping->validateSharedAllocations($schedule->id, $outcomes);

        return $outcomes;
    }

    private function componentTaskIds(array $assessment, ?array $previous, string $component, array $taskIds, int $weight): array
    {
        $field = $component.'_task_ids';
        $previousIds = $weight === 0 ? [] : array_intersect($previous[$field] ?? [], $taskIds);

        return array_values(array_unique(array_map('intval', $assessment[$field] ?? $previousIds)));
    }

    private function weightUnits(float|string $value): int
    {
        return (int) round((float) $value * 100);
    }

    public function saveScores(User $user, CpmkPlan $plan, int $studentId, array $input): void
    {
        abort_unless($this->canGrade($user), 403);

        DB::transaction(function () use ($plan, $studentId, $input): void {
            $plan = CpmkPlan::query()->lockForUpdate()->findOrFail($plan->id);
            abort_if($plan->finalized_at, 403);
            $this->students($plan)->findOrFail($studentId);

            $rules = [];
            $assessmentKeys = [];
            foreach ($plan->outcomes as $outcome) {
                foreach ($outcome['assessments'] as $assessment) {
                    $assessmentKeys[] = $assessment['key'];
                    foreach (self::COMPONENTS as $component) {
                        if ($assessment[$component.'_weight'] > 0) {
                            $rules[$assessment['key'].'.'.$component] = ['nullable', 'numeric', 'decimal:0,2', 'between:0,100'];
                        }
                    }
                }
            }

            if (array_diff(array_keys($input), $assessmentKeys) !== []) {
                throw ValidationException::withMessages(['grading' => 'Pengaturan asesmen sudah berubah. Pilih ulang mahasiswa sebelum menyimpan.']);
            }

            $marks = Validator::make($input, $rules)->validate();

            foreach ($marks as $key => $values) {
                $scores = [];
                foreach ($values as $component => $value) {
                    $scores[$component.'_score'] = $value === '' ? null : $value;
                }

                $score = $plan->scores()->firstOrNew(['student_user_id' => $studentId, 'assessment_key' => $key]);
                $score->fill($scores);

                if ($score->lecturer_score === null && $score->assistant_score === null) {
                    if ($score->exists) {
                        $score->delete();
                    }
                } else {
                    $score->save();
                }
            }
        }, 3);
    }

    public function mappedTaskScores(CpmkPlan $plan, string $component, array $studentIds, string $mode = 'score', bool $allowSharedLegacy = true): Collection
    {
        $sources = $this->taskMapping->sources($plan, $component, $mode, $allowSharedLegacy);
        if ($sources->isEmpty() || $studentIds === []) {
            return collect();
        }

        return TaskDetail::query()
            ->whereIntegerInRaw('user_id', $studentIds)
            ->whereIntegerInRaw('task_id', $sources->flatMap(fn (array $source): array => $source['tasks']->keys()->all())->unique()->all())
            ->where('score', $mode === 'points' ? '>=' : '>', 0)
            ->where('score', '<=', 100)
            ->get(['user_id', 'task_id', 'score'])
            ->groupBy('user_id')
            ->map(function (Collection $details) use ($sources, $mode): Collection {
                $byTask = $details->pluck('score', 'task_id');

                return $sources
                    ->map(fn (array $source): ?float => $this->scoreFromTasks($source, $byTask, $mode))
                    ->filter(fn (?float $score): bool => $score !== null);
            });
    }

    private function scoreFromTasks(array $source, Collection $byTask, string $mode): ?float
    {
        $tasks = $source['tasks'];
        $total = 0.0;
        foreach ($tasks as $taskId => $weight) {
            $score = $byTask->get($taskId);
            if ($score === null || ($mode === 'points' && $score > $weight + 0.00001)) {
                return null;
            }

            $total += $mode === 'points' || $tasks->count() === 1 ? (float) $score : $score * $weight;
        }

        return round(match (true) {
            $mode === 'points' => $total * ($source['point_fraction'] ?? 1) * 100 / $source['weight'],
            $tasks->count() === 1 => $total,
            default => $total / $source['weight'],
        }, 2);
    }

    public function copyMappedTaskScores(User $user, CpmkPlan $plan, string $component, string $mode = 'score'): int
    {
        abort_unless($this->canGrade($user), 403);
        abort_unless(in_array($component, [...self::COMPONENTS, 'both'], true) && in_array($mode, ['score', 'points'], true), 422);

        return DB::transaction(function () use ($plan, $component, $mode): int {
            $plan = CpmkPlan::query()->lockForUpdate()->findOrFail($plan->id);
            abort_if($plan->finalized_at, 403);
            $studentIds = $this->students($plan)->pluck('id')->all();
            $copied = 0;

            foreach ($component === 'both' ? self::COMPONENTS : [$component] as $target) {
                $marks = $this->mappedTaskScores($plan, $target, $studentIds, $mode, allowSharedLegacy: $component !== 'both');
                $copied += $this->storeMissingTaskScores($plan, $target.'_score', $marks);
            }

            return $copied;
        }, 3);
    }

    private function storeMissingTaskScores(CpmkPlan $plan, string $field, Collection $marks): int
    {
        $alreadyFilled = $plan->scores()
            ->whereIntegerInRaw('student_user_id', $marks->keys()->all())
            ->whereNotNull($field)
            ->get(['student_user_id', 'assessment_key'])
            ->groupBy('student_user_id')
            ->map(fn (Collection $scores): Collection => $scores->keyBy('assessment_key'));
        $updates = [];

        foreach ($marks as $studentId => $scores) {
            foreach ($scores as $key => $score) {
                if ($alreadyFilled->get($studentId)?->has($key)) {
                    continue;
                }

                $updates[] = [
                    'cpmk_plan_id' => $plan->id,
                    'student_user_id' => $studentId,
                    'assessment_key' => $key,
                    $field => $score,
                ];
            }
        }

        foreach (array_chunk($updates, 100) as $chunk) {
            $plan->scores()->upsert($chunk, ['cpmk_plan_id', 'student_user_id', 'assessment_key'], [$field]);
        }

        return count($updates);
    }

    public function recap(CpmkPlan $plan, bool $includeTaskPreview = false, ?int $studentId = null): Collection
    {
        $students = $this->students($plan)
            ->when($studentId !== null, fn (Builder $query) => $query->whereKey($studentId))
            ->get(['id', 'email', 'name']);
        $scores = $plan->scores()->whereIn('student_user_id', $students->modelKeys())->get()->groupBy('student_user_id');
        $taskPreview = [];

        if ($includeTaskPreview && ! $plan->finalized_at) {
            foreach (self::COMPONENTS as $component) {
                $taskPreview[$component] = $this->mappedTaskScores($plan, $component, $students->modelKeys(), 'points', allowSharedLegacy: false);
            }
        }

        return $students->map(function (User $student) use ($plan, $scores, $taskPreview): array {
            $marks = ($scores->get($student->id) ?? collect())->keyBy('assessment_key');
            $outcomes = [];
            $weightedOutcomes = [];
            $final = 0.0;
            $complete = true;
            $usesPreview = false;

            foreach ($plan->outcomes as $outcome) {
                $points = ['lecturer' => 0.0, 'assistant' => 0.0];
                $weights = ['lecturer' => 0.0, 'assistant' => 0.0];
                $missing = ['lecturer' => false, 'assistant' => false];

                foreach ($outcome['assessments'] as $assessment) {
                    $mark = $marks->get($assessment['key']);

                    foreach (self::COMPONENTS as $component) {
                        $weight = $assessment[$component.'_weight'];
                        if ($weight <= 0) {
                            continue;
                        }

                        $value = $mark?->{$component.'_score'};
                        if ($value === null && isset($taskPreview[$component])) {
                            $value = $taskPreview[$component]->get($student->id)?->get($assessment['key']);
                            $usesPreview = $usesPreview || $value !== null;
                        }

                        $weights[$component] += $weight;
                        $missing[$component] = $missing[$component] || $value === null;
                        $points[$component] += (float) $value * $weight;
                    }
                }

                $outcomeComplete = ! in_array(true, $missing, true);
                $weightedPoints = array_sum($points);
                $lecturerComplete = ! $missing['lecturer'] && $weights['lecturer'] > 0;
                $assistantComplete = ! $missing['assistant'] && $weights['assistant'] > 0;
                $outcomes[$outcome['code']] = [
                    'lecturer' => $lecturerComplete ? round($points['lecturer'] / $weights['lecturer'], 2) : null,
                    'assistant' => $assistantComplete ? round($points['assistant'] / $weights['assistant'], 2) : null,
                    'combined' => $outcomeComplete ? round($weightedPoints / $outcome['weight'], 2) : null,
                ];
                $weightedOutcomes[$outcome['code']] = [
                    'lecturer' => $lecturerComplete ? round($points['lecturer'] / 100, 2) : null,
                    'assistant' => $assistantComplete ? round($points['assistant'] / 100, 2) : null,
                    'combined' => $outcomeComplete ? round($weightedPoints / 100, 2) : null,
                ];

                $complete = $complete && $outcomeComplete;
                $final += $weightedPoints / 100;
            }

            return [
                'student' => $student,
                'outcomes' => $outcomes,
                'weighted_outcomes' => $weightedOutcomes,
                'final' => $complete ? round($final, 2) : null,
                'uses_task_preview' => $usesPreview,
            ];
        });
    }

    public function finalize(User $user, CpmkPlan $plan): void
    {
        abort_unless($this->canGrade($user), 403);

        DB::transaction(function () use ($plan): void {
            $plan = CpmkPlan::query()->lockForUpdate()->findOrFail($plan->id);

            $rows = $this->recap($plan);
            if ($rows->isEmpty() || $rows->contains(fn (array $row): bool => $row['final'] === null)) {
                throw ValidationException::withMessages(['grading' => 'Lengkapi semua nilai mahasiswa sebelum finalisasi.']);
            }

            $plan->update(['finalized_at' => $plan->finalized_at ?? now()]);
        }, 3);
    }

    public function reopen(User $user, CpmkPlan $plan): void
    {
        abort_unless($this->isSuperadmin($user), 403);

        $plan->update(['finalized_at' => null]);
    }
}
