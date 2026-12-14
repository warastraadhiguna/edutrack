<?php

namespace App\Services;

use App\Models\Registration;
use App\Models\Schedule;
use App\Models\TaskDetail;
use App\Support\GradeReference;
use Illuminate\Database\Eloquent\Builder;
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

        return (float) TaskDetail::query()
            ->where('user_id', $registration->student_user_id)
            ->whereHas('task', fn (Builder $tasks) => $tasks->where('schedule_id', $registration->schedule_id))
            ->sum('score');
    }

    public function suggestedScore(Registration $registration): ?float
    {
        $plan = $registration->schedule?->cpmkPlan;

        if ($plan?->finalized_at && $registration->student_user_id) {
            $final = $this->grading->recap($plan)
                ->first(fn (array $row): bool => $row['student']->id === (int) $registration->student_user_id)['final'] ?? null;

            if ($final !== null) {
                return $final;
            }
        }

        $total = $this->taskTotal($registration);

        return $total > 0 && $total <= 100 ? $total : null;
    }
}
