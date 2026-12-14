<?php

namespace App\Services;

use App\Models\CpmkPlan;
use App\Models\Registration;
use App\Models\Schedule;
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

    public function schedules(User $user): Builder
    {
        return Schedule::query()
            ->whereHas('period', fn (Builder $period) => $period->where('default', true))
            ->when(
                ! $this->isSuperadmin($user),
                fn (Builder $query) => $query->whereHas('cpmkPlan', fn (Builder $plan) => $plan
                    ->where(fn (Builder $assignment) => $assignment
                        ->where('lecturer_id', $user->id)
                        ->orWhere('assistant_id', $user->id)))
            );
    }

    public function isSuperadmin(User $user): bool
    {
        return $user->role?->name === 'superadmin';
    }

    public function editableComponents(User $user, CpmkPlan $plan): array
    {
        if ($this->isSuperadmin($user)) {
            return self::COMPONENTS;
        }

        return match ($user->id) {
            $plan->lecturer_id => ['lecturer'],
            $plan->assistant_id => ['assistant'],
            default => [],
        };
    }

    public function canReview(User $user, CpmkPlan $plan): bool
    {
        return in_array('lecturer', $this->editableComponents($user, $plan), true);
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

            $assignments = Validator::make($input, [
                'lecturer_id' => ['nullable', 'integer', 'exists:users,id'],
                'assistant_id' => ['nullable', 'integer', 'different:lecturer_id', 'exists:users,id'],
            ], [], ['assistant_id' => 'asisten', 'lecturer_id' => 'dosen'])->validate();

            $graderIds = array_filter(array_values($assignments));
            if (Registration::query()->where('schedule_id', $schedule->id)->whereIn('student_user_id', $graderIds)->exists()) {
                throw ValidationException::withMessages(['assistant_id' => 'Penilai tidak boleh terdaftar sebagai peserta kelas ini.']);
            }

            $plan ??= $schedule->cpmkPlan()->make();
            $plan->fill($assignments);

            // Existing marks keep their original assessment keys and weights.
            if (! $plan->finalized_at && (! $plan->exists || ! $plan->scores()->exists())) {
                $plan->outcomes = $this->validateOutcomes($schedule, $input);
            }

            $plan->save();
        }, 3);
    }

    private function validateOutcomes(Schedule $schedule, array $input): array
    {
        $weight = ['required', 'numeric', 'decimal:0,2', 'between:0,100'];
        $data = Validator::make($input, [
            'outcomes' => ['required', 'array', 'max:30'],
            'outcomes.*.code' => ['required', 'string', 'max:40', 'alpha_dash:ascii', 'distinct:ignore_case'],
            'outcomes.*.weight' => [...$weight, 'gt:0'],
            'outcomes.*.assessments' => ['required', 'array', 'max:50'],
            'outcomes.*.assessments.*.name' => ['required', 'string', 'max:150'],
            'outcomes.*.assessments.*.lecturer_weight' => $weight,
            'outcomes.*.assessments.*.assistant_weight' => $weight,
            'outcomes.*.assessments.*.task_ids' => ['nullable', 'array'],
            'outcomes.*.assessments.*.task_ids.*' => [
                'integer',
                Rule::exists('tasks', 'id')->where('schedule_id', $schedule->id),
            ],
        ])->validate();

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

                $allocation += $lecturer + $assistant;
                $assessments[] = [
                    'key' => (string) Str::uuid(),
                    'name' => $assessment['name'],
                    'lecturer_weight' => $lecturer / 100,
                    'assistant_weight' => $assistant / 100,
                    'task_ids' => array_values(array_unique(array_map('intval', $assessment['task_ids'] ?? []))),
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

        return $outcomes;
    }

    private function weightUnits(float|string $value): int
    {
        return (int) round((float) $value * 100);
    }

    public function saveScores(User $user, CpmkPlan $plan, int $studentId, array $input): void
    {
        DB::transaction(function () use ($user, $plan, $studentId, $input): void {
            $plan = CpmkPlan::query()->lockForUpdate()->findOrFail($plan->id);
            $components = $this->editableComponents($user, $plan);
            abort_if($components === [], 403);
            abort_if($plan->finalized_at, 403);
            $this->students($plan)->findOrFail($studentId);

            $rules = [];
            $assessmentKeys = [];
            foreach ($plan->outcomes as $outcome) {
                foreach ($outcome['assessments'] as $assessment) {
                    $assessmentKeys[] = $assessment['key'];
                    foreach ($components as $component) {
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

    public function recap(CpmkPlan $plan): Collection
    {
        $students = $this->students($plan)->get(['id', 'email', 'name']);
        $scores = $plan->scores()->whereIn('student_user_id', $students->modelKeys())->get()->groupBy('student_user_id');

        return $students->map(function (User $student) use ($plan, $scores): array {
            $marks = ($scores->get($student->id) ?? collect())->keyBy('assessment_key');
            $outcomes = [];
            $final = 0.0;
            $complete = true;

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
                        $weights[$component] += $weight;
                        $missing[$component] = $missing[$component] || $value === null;
                        $points[$component] += (float) $value * $weight;
                    }
                }

                $outcomeComplete = ! in_array(true, $missing, true);
                $weightedPoints = array_sum($points);
                $outcomes[$outcome['code']] = [
                    'lecturer' => ! $missing['lecturer'] && $weights['lecturer'] > 0 ? round($points['lecturer'] / $weights['lecturer'], 2) : null,
                    'assistant' => ! $missing['assistant'] && $weights['assistant'] > 0 ? round($points['assistant'] / $weights['assistant'], 2) : null,
                    'combined' => $outcomeComplete ? round($weightedPoints / $outcome['weight'], 2) : null,
                ];

                $complete = $complete && $outcomeComplete;
                $final += $weightedPoints / 100;
            }

            return [
                'student' => $student,
                'outcomes' => $outcomes,
                'final' => $complete ? round($final, 2) : null,
            ];
        });
    }

    public function finalize(User $user, CpmkPlan $plan): void
    {
        DB::transaction(function () use ($user, $plan): void {
            $plan = CpmkPlan::query()->lockForUpdate()->findOrFail($plan->id);
            abort_unless($this->canReview($user, $plan), 403);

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
