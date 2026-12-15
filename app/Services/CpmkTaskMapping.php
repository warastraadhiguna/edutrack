<?php

namespace App\Services;

use App\Models\CpmkPlan;
use App\Models\Task;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class CpmkTaskMapping
{
    public function sources(CpmkPlan $plan, string $component, string $mode, bool $allowSharedLegacy): Collection
    {
        $tasks = $this->tasks($plan->schedule_id);
        $shared = $this->sharedAllocations($plan->outcomes, $tasks);

        return collect($plan->outcomes)->pluck('assessments')->flatten(1)
            ->filter(fn (array $assessment): bool => $assessment[$component.'_weight'] > 0)
            ->mapWithKeys(function (array $assessment) use ($tasks, $component, $mode, $allowSharedLegacy, $shared): array {
                $weight = $assessment[$component.'_weight'];
                $key = $assessment['key'];
                if (array_key_exists($key, $shared)) {
                    $allocation = $shared[$key];
                    if ($allocation === null) {
                        return [];
                    }

                    return [$key => [
                        'weight' => $weight,
                        'tasks' => collect([$allocation['task_id'] => $allocation['task_weight']]),
                        'point_fraction' => $weight / $allocation['task_weight'],
                    ]];
                }

                $field = $component.'_task_ids';
                $legacyIds = $assessment['task_ids'] ?? [];
                $specific = $this->suggestSplit($assessment, $tasks)
                    ?: ($this->hasSplit($assessment) ? $assessment : []);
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

                return [$key => ['weight' => $weight, 'tasks' => $selected->pluck('percentage', 'id')]];
            });
    }

    public function validateSharedAllocations(int $scheduleId, array $outcomes): void
    {
        $this->sharedAllocations($outcomes, $this->tasks($scheduleId), validate: true);
    }

    private function sharedAllocations(array $outcomes, Collection $tasks, bool $validate = false): array
    {
        $byTask = [];
        foreach ($outcomes as $outcome) {
            foreach ($outcome['assessments'] as $assessment) {
                foreach (CpmkPlan::linkedTaskIds($assessment) as $taskId) {
                    $byTask[$taskId][] = ['outcome' => $outcome['code'], 'assessment' => $assessment];
                }
            }
        }

        $allocations = [];
        foreach ($byTask as $taskId => $links) {
            if (count(array_unique(array_column($links, 'outcome'))) < 2) {
                continue;
            }

            $task = $tasks->get($taskId);
            $taskWeight = round((float) $task?->percentage, 2);
            $total = 0.0;
            $valid = $taskWeight > 0;
            foreach (array_column($links, 'assessment') as $assessment) {
                $total += $assessment['lecturer_weight'] + $assessment['assistant_weight'];
                $valid = $valid && count(CpmkPlan::linkedTaskIds($assessment)) === 1
                    && $this->weightedComponentCount($assessment) === 1;
            }

            $valid = $valid && round($total, 2) === $taskWeight;
            if ($validate && ! $valid) {
                $name = $task?->name ?? 'Tugas terkait';

                throw ValidationException::withMessages([
                    'outcomes' => "Untuk membagi {$name} antar-CPMK, gunakan satu tugas dan satu komponen berbobot per asesmen. Total bobot bagiannya harus sama dengan persentase tugas ({$taskWeight}%).",
                ]);
            }

            foreach (array_column($links, 'assessment') as $assessment) {
                $allocations[$assessment['key']] = $valid ? ['task_id' => $taskId, 'task_weight' => $taskWeight] : null;
            }
        }

        return $allocations;
    }

    private function suggestSplit(array $assessment, Collection $tasks): array
    {
        $ids = CpmkPlan::linkedTaskIds($assessment);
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

        $assistantIds = $assessment['assistant_task_ids'] ?? [];
        $lecturerIds = $assessment['lecturer_task_ids'] ?? [];
        [$assistant, $lecturer] = $selected->partition(fn (Task $task): bool => match (true) {
            in_array($task->id, $assistantIds, true) => true,
            in_array($task->id, $lecturerIds, true) => false,
            default => preg_match('/\A(?:asistensi|asisten|asdos|praktikum)\b/i', trim($task->name)) === 1,
        });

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
