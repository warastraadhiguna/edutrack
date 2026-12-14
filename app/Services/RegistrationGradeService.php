<?php

namespace App\Services;

use App\Models\Registration;
use App\Models\Schedule;
use App\Models\TaskDetail;
use App\Models\User;
use App\Support\GradeReference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

class RegistrationGradeService
{
    public function __construct(private readonly CpmkGradingService $grading) {}

    public function letter(float $score, ?Schedule $schedule = null): string
    {
        $reference = $schedule?->grade_reference ?: GradeReference::DEFAULT;

        foreach ($reference as $row) {
            if ($score >= $row['minimum']) {
                return $row['grade'];
            }
        }

        throw new LogicException('Acuan grade harus mencakup nilai yang diberikan.');
    }

    public function taskTotal(Registration $registration): float
    {
        if (! $registration->student_user_id || ! $registration->schedule_id) {
            return 0;
        }

        return (float) $this->taskScores($registration->schedule_id)
            ->where('user_id', $registration->student_user_id)
            ->sum('score');
    }

    private function taskScores(int $scheduleId): Builder
    {
        return TaskDetail::query()
            ->whereHas('task', fn (Builder $tasks) => $tasks->where('schedule_id', $scheduleId));
    }

    public function suggestedScore(Registration $registration): ?float
    {
        $final = $this->finalScores($registration->schedule)->get($registration->student_user_id);

        return $final ?? $this->usableTaskTotal($this->taskTotal($registration));
    }

    private function finalScores(?Schedule $schedule): Collection
    {
        $plan = $schedule?->cpmkPlan;

        return $plan?->finalized_at
            ? $this->grading->recap($plan)->mapWithKeys(fn (array $row): array => [$row['student']->id => $row['final']])
            : collect();
    }

    private function usableTaskTotal(float $total): ?float
    {
        return $total > 0 && $total <= 100 ? $total : null;
    }

    /** @return array{updated: int, overwritten: int, unchanged: int, skipped: int} */
    public function previewBulk(Builder $filteredRegistrations): array
    {
        return $this->bulkChanges($filteredRegistrations)['counts'];
    }

    /** @return array{updated: int, overwritten: int, unchanged: int, skipped: int} */
    public function applyBulk(User $actor, Builder $filteredRegistrations): array
    {
        abort_unless($this->grading->isSuperadmin($actor), 403);

        return DB::transaction(function () use ($filteredRegistrations): array {
            $result = $this->bulkChanges($filteredRegistrations, lock: true);

            foreach ($result['byGrade'] as $grade => $ids) {
                Registration::query()->whereIntegerInRaw('id', $ids)->update(['grade' => $grade]);
            }

            return $result['counts'];
        }, 3);
    }

    private function bulkChanges(Builder $filteredRegistrations, bool $lock = false): array
    {
        $registrations = (clone $filteredRegistrations)
            ->withoutEagerLoads()
            ->with('schedule.cpmkPlan')
            ->reorder('registrations.id')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->get();
        $counts = ['updated' => 0, 'overwritten' => 0, 'unchanged' => 0, 'skipped' => 0];
        $byGrade = [];

        foreach ($registrations->groupBy('schedule_id') as $class) {
            $schedule = $class->first()->schedule;
            $finals = $this->finalScores($schedule);
            $totals = $schedule === null ? collect() : $this->taskScores($schedule->id)
                ->whereIntegerInRaw('user_id', $class->pluck('student_user_id')->filter()->unique()->values()->all())
                ->groupBy('user_id')
                ->selectRaw('user_id, sum(score) as total_score')
                ->pluck('total_score', 'user_id');

            foreach ($class as $registration) {
                $studentId = $registration->student_user_id;
                $score = $finals->get($studentId) ?? $this->usableTaskTotal((float) $totals->get($studentId));

                if ($score === null) {
                    $counts['skipped']++;

                    continue;
                }

                $grade = $this->letter($score, $schedule);
                if ($registration->grade === $grade) {
                    $counts['unchanged']++;

                    continue;
                }

                $byGrade[$grade][] = $registration->id;
                $counts['updated']++;
                $counts['overwritten'] += (int) filled($registration->grade);
            }
        }

        return compact('byGrade', 'counts');
    }
}
