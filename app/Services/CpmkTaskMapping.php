<?php

namespace App\Services;

use App\Models\CpmkPlan;
use App\Models\Schedule;
use App\Models\Task;
use Illuminate\Support\Collection;

class CpmkTaskMapping
{
    public function suggestedOutcomes(Schedule $schedule, array $outcomes): array
    {
        $tasks = $this->tasks($schedule->id);

        foreach ($outcomes as &$outcome) {
            foreach ($outcome['assessments'] as &$assessment) {
                $assessment = array_replace($assessment, $this->suggestSplit($assessment, $tasks));
            }
            unset($assessment);
        }
        unset($outcome);

        return $outcomes;
    }

    public function sources(CpmkPlan $plan, string $component, string $mode, bool $allowSharedLegacy): Collection
    {
        $tasks = $this->tasks($plan->schedule_id);

        return collect($plan->outcomes)->pluck('assessments')->flatten(1)
            ->filter(fn (array $assessment): bool => $assessment[$component.'_weight'] > 0)
            ->mapWithKeys(function (array $assessment) use ($tasks, $component, $mode, $allowSharedLegacy): array {
                $weight = $assessment[$component.'_weight'];
                $field = $component.'_task_ids';
                $legacyIds = $assessment['task_ids'] ?? [];
                $specific = $this->hasSplit($assessment)
                    ? $assessment
                    : ($mode === 'points' ? $this->suggestSplit($assessment, $tasks) : []);
                $ids = $specific !== [] ? ($specific[$field] ?? []) : (
                    count($legacyIds) === 1 && ($allowSharedLegacy || $this->weightedComponentCount($assessment) === 1)
                        ? $legacyIds
                        : []
                );
                $selected = $tasks->only($ids);

                if ($ids === [] || $selected->count() !== count($ids)) {
                    return [];
                }

                if (($mode === 'points' || $selected->count() > 1) && ! $this->matchesWeight($selected, $weight)) {
                    return [];
                }

                return [$assessment['key'] => ['weight' => $weight, 'tasks' => $selected->pluck('percentage', 'id')]];
            });
    }

    private function suggestSplit(array $assessment, Collection $tasks): array
    {
        if ($this->hasSplit($assessment)) {
            return [];
        }

        $ids = $assessment['task_ids'] ?? [];
        $selected = $tasks->only($ids);
        if ($ids === [] || $selected->count() !== count($ids)) {
            return [];
        }

        if ($this->weightedComponentCount($assessment) === 1) {
            $component = $assessment['lecturer_weight'] > 0 ? 'lecturer' : 'assistant';

            return $this->matchesWeight($selected, $assessment[$component.'_weight'])
                ? [$component.'_task_ids' => array_values($selected->modelKeys())]
                : [];
        }

        [$assistant, $lecturer] = $selected->partition(
            fn (Task $task): bool => preg_match('/\A(?:asistensi|asisten|asdos|praktikum)\b/i', trim($task->name)) === 1
        );

        return $this->matchesWeight($lecturer, $assessment['lecturer_weight'])
            && $this->matchesWeight($assistant, $assessment['assistant_weight'])
            ? ['lecturer_task_ids' => array_values($lecturer->modelKeys()), 'assistant_task_ids' => array_values($assistant->modelKeys())]
            : [];
    }

    private function hasSplit(array $assessment): bool
    {
        return filled($assessment['lecturer_task_ids'] ?? null) || filled($assessment['assistant_task_ids'] ?? null);
    }

    private function weightedComponentCount(array $assessment): int
    {
        return (int) ($assessment['lecturer_weight'] > 0) + (int) ($assessment['assistant_weight'] > 0);
    }

    private function matchesWeight(Collection $tasks, float $weight): bool
    {
        return $tasks->isNotEmpty()
            && $tasks->every(fn (Task $task): bool => $task->percentage > 0)
            && round((float) $tasks->sum('percentage'), 2) === round($weight, 2);
    }

    private function tasks(int $scheduleId): Collection
    {
        return Task::query()->where('schedule_id', $scheduleId)->get(['id', 'name', 'percentage'])->keyBy('id');
    }
}
