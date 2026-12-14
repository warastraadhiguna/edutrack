<?php

namespace App\Services;

use App\Models\Registration;
use App\Models\Schedule;
use App\Models\Task;
use App\Models\TaskDetail;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class BatchTaskDetailService
{
    public function activeSchedules(): Builder
    {
        return Schedule::query()->whereHas('period', fn (Builder $period) => $period->where('default', true));
    }

    public function students(int $scheduleId): Builder
    {
        return User::query()->whereIn('id', Registration::query()
            ->select('student_user_id')
            ->where('schedule_id', $scheduleId)
            ->whereIn('schedule_id', $this->activeSchedules()->select('id')));
    }

    public function tasks(int $scheduleId): Builder
    {
        return Task::query()
            ->where('schedule_id', $scheduleId)
            ->whereIn('schedule_id', $this->activeSchedules()->select('id'));
    }

    /** @return array{created: int, skipped: int} */
    public function create(User $actor, array $input): array
    {
        Gate::forUser($actor)->authorize('createForStudents', TaskDetail::class);

        $data = Validator::make($input, [
            'schedule_id' => ['required', 'integer'],
            'task_id' => ['required', 'integer'],
            'student_ids' => ['required', 'array', 'min:1'],
            'student_ids.*' => ['required', 'integer'],
            'document_link' => ['nullable', 'string', 'max:250', 'url:https', 'regex:~\Ahttps://(?:drive|docs)\.google\.com/~i'],
        ], [], [
            'schedule_id' => 'mata kuliah',
            'task_id' => 'tugas',
            'student_ids' => 'mahasiswa',
            'document_link' => 'tautan dokumen',
        ])->validate();

        $scheduleId = (int) $data['schedule_id'];
        $studentIds = array_unique(array_map('intval', $data['student_ids']));
        $link = $data['document_link'] ?? '';

        return DB::transaction(function () use ($scheduleId, $data, $studentIds, $link): array {
            $task = $this->tasks($scheduleId)->lockForUpdate()->find($data['task_id']);

            if ($task === null) {
                throw ValidationException::withMessages(['task_id' => 'Pilih tugas dari jadwal pada periode aktif.']);
            }

            if ($this->students($scheduleId)->whereKey($studentIds)->count() !== count($studentIds)) {
                throw ValidationException::withMessages(['student_ids' => 'Semua mahasiswa pilihan harus terdaftar di jadwal tersebut.']);
            }

            $created = 0;
            foreach ($studentIds as $studentId) {
                $detail = TaskDetail::query()->firstOrCreate([
                    'task_id' => $task->id,
                    'user_id' => $studentId,
                ], ['document_link' => $link]);

                $created += (int) $detail->wasRecentlyCreated;
            }

            return ['created' => $created, 'skipped' => count($studentIds) - $created];
        }, 3);
    }
}
