<?php

namespace App\Services;

use App\Models\Schedule;
use App\Models\Task;

class CpmkPboTemplate
{
    public function outcomes(Schedule $schedule): array
    {
        if (! preg_match('/^TC613[A-Z]?$/i', trim($schedule->subject?->code ?? ''))) {
            return [];
        }

        $tasks = Task::query()->where('schedule_id', $schedule->id)->get(['id', 'name']);
        $definitions = [
            [22, [
                ['Lingkungan pengembangan Java', 2, 1, [1]],
                ['Sequence dan selection', 2, 2, [2]],
                ['Perulangan dan try-catch', 3, 2, [3]],
                ['Array dan method', 3, 2, [4]],
                ['Operasi string, stream, dan file', 3, 2, [5]],
            ]],
            [32, [
                ['Class, object, atribut, method, dan access modifier', 2, 2, [6]],
                ['Enkapsulasi, konstruktor, dan overloading', 2, 2, [7]],
                ['Tes Tengah Semester', 18, 2, [8]],
                ['Package, import, dan program multi-class', 2, 2, [9]],
            ]],
            [13, [
                ['Inheritance', 4, 2, [10]],
                ['Polimorfisme, abstract class, dan interface', 5, 2, [11, 12]],
            ]],
            [33, [
                ['Konektivitas basis data (JDBC)', 2, 2, [13]],
                ['GUI dan event handling', 2, 2, []],
                ['Proyek akhir dan presentasi', 20, 5, []],
            ]],
        ];

        $outcomes = [];

        foreach ($definitions as $index => [$weight, $assessments]) {
            $items = [];
            foreach ($assessments as [$name, $lecturer, $assistant, $numbers]) {
                $taskIds = $tasks->filter(function (Task $task) use ($numbers): bool {
                    return preg_match('/^tugas\s*(\d+)\b/i', trim($task->name), $match)
                        && in_array((int) $match[1], $numbers, true);
                })->modelKeys();

                $items[] = [
                    'name' => $name,
                    'lecturer_weight' => $lecturer,
                    'assistant_weight' => $assistant,
                    'task_ids' => $taskIds,
                ];
            }

            $outcomes[] = ['code' => 'CPMKTC613'.($index + 1), 'weight' => $weight, 'assessments' => $items];
        }

        return $outcomes;
    }
}
