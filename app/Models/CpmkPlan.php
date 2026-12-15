<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CpmkPlan extends Model
{
    protected $fillable = ['outcomes', 'finalized_at'];

    protected function casts(): array
    {
        return [
            'outcomes' => 'array',
            'finalized_at' => 'datetime',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(Schedule::class);
    }

    public function scores(): HasMany
    {
        return $this->hasMany(CpmkScore::class);
    }

    /** @return list<string> */
    public function codesForTask(int $taskId): array
    {
        $codes = [];

        foreach ($this->outcomes as $outcome) {
            foreach ($outcome['assessments'] as $assessment) {
                if (in_array($taskId, self::linkedTaskIds($assessment), true)) {
                    $codes[] = $outcome['code'];

                    break;
                }
            }
        }

        return $codes;
    }

    public static function linkedTaskIds(array $assessment): array
    {
        return array_values(array_unique([
            ...($assessment['task_ids'] ?? []),
            ...($assessment['lecturer_task_ids'] ?? []),
            ...($assessment['assistant_task_ids'] ?? []),
        ]));
    }

    public function outcomesForEditing(): array
    {
        return array_map(function (array $outcome): array {
            $outcome['assessments'] = array_map(static function (array $assessment): array {
                $assessment['task_ids'] = self::linkedTaskIds($assessment);
                unset($assessment['lecturer_task_ids'], $assessment['assistant_task_ids']);

                return $assessment;
            }, $outcome['assessments']);

            return $outcome;
        }, $this->outcomes);
    }
}
