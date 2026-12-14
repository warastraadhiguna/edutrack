<?php

namespace App\Services;

use App\Models\TaskDetail;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BatchTaskScoreService
{
    public function __construct(private readonly BatchTaskDetailService $batch) {}

    public function preview(User $actor, array $input): array
    {
        Gate::forUser($actor)->authorize('createForStudents', TaskDetail::class);

        return $this->prepare($input)['rows'];
    }

    /** @return array{updated: int, created: int, skipped: int, unchanged: int} */
    public function import(User $actor, array $input): array
    {
        Gate::forUser($actor)->authorize('createForStudents', TaskDetail::class);

        return DB::transaction(function () use ($input): array {
            $prepared = $this->prepare($input, lock: true);
            $result = ['updated' => 0, 'created' => 0, 'skipped' => 0, 'unchanged' => 0];

            foreach ($prepared['rows'] as $row) {
                if (in_array($row['status'], ['skipped', 'unchanged'], true)) {
                    $result[$row['status']]++;

                    continue;
                }

                $detail = TaskDetail::query()->firstOrCreate([
                    'task_id' => $prepared['task_id'],
                    'user_id' => $row['student_id'],
                ], ['document_link' => '', 'score' => $row['score']]);

                if ($detail->wasRecentlyCreated) {
                    $result['created']++;
                } else {
                    $detail->update(['score' => $row['score']]);
                    $result['updated']++;
                }
            }

            return $result;
        }, 3);
    }

    private function prepare(array $input, bool $lock = false): array
    {
        $data = Validator::make($input, [
            'schedule_id' => ['required', 'integer'],
            'task_id' => ['required', 'integer'],
            'scale' => ['required', Rule::in([10, 100])],
            'score_rows' => ['required', 'string', 'max:50000'],
            'create_missing' => ['nullable', 'boolean'],
        ])->validate();
        $task = $this->batch->tasks((int) $data['schedule_id'])
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->find($data['task_id']);

        if ($task === null) {
            throw ValidationException::withMessages(['task_id' => 'Pilih tugas dari jadwal pada periode aktif.']);
        }

        $students = $this->batch->students((int) $task->schedule_id)->get(['id', 'name', 'email'])
            ->groupBy(fn (User $student): string => Str::before($student->email, '@'));
        $details = $task->taskDetails()
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get(['user_id', 'score'])
            ->keyBy('user_id');
        $createMissing = (bool) ($data['create_missing'] ?? false);
        $scale = (int) $data['scale'];
        $rows = [];
        $errors = [];

        foreach ($this->parse($data['score_rows'], $scale) as $nim => $score) {
            $matches = $students->get($nim);
            if ($matches?->count() !== 1) {
                $errors[] = $matches === null
                    ? "NIM {$nim} tidak terdaftar di mata kuliah ini."
                    : "NIM {$nim} cocok dengan lebih dari satu akun di mata kuliah ini.";

                continue;
            }

            $student = $matches->first();
            $detail = $details->get($student->id);
            $previous = $detail === null ? null : round((float) $detail->score, 2);
            $rows[] = [
                'nim' => (string) $nim,
                'student_id' => $student->id,
                'name' => $student->name,
                'previous' => $previous,
                'score' => $score,
                'status' => match (true) {
                    $detail === null => $createMissing ? 'created' : 'skipped',
                    $previous === $score => 'unchanged',
                    default => 'updated',
                },
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(['score_rows' => $errors]);
        }

        return ['task_id' => $task->id, 'rows' => $rows];
    }

    private function parse(string $text, int $scale): array
    {
        $scores = [];
        $errors = [];
        $seen = [];
        $first = true;

        foreach (preg_split('/\R/u', $text) ?: [] as $index => $line) {
            $line = trim(Str::chopStart($line, "\u{FEFF}"));
            if ($line === '') {
                continue;
            }

            $columns = array_map(fn (string $column): string => trim(trim($column), '"'), preg_split('/\t|;|,|\s+/', $line, 2) ?: []);
            $lineNumber = $index + 1;
            if ($first && strcasecmp($columns[0], 'NIM') === 0) {
                $first = false;

                continue;
            }
            $first = false;

            [$nim, $value] = array_pad($columns, 2, '');
            if (! preg_match('/\A[0-9]+\z/', $nim) || ! preg_match('/\A[0-9]+(?:[.,][0-9]{1,2})?\z/', $value)) {
                $errors[] = "Baris {$lineNumber} harus berisi NIM dan nilai dengan maksimal dua angka desimal.";

                continue;
            }

            if (isset($seen[$nim])) {
                $errors[] = "NIM {$nim} muncul lebih dari sekali.";

                continue;
            }
            $seen[$nim] = true;

            $score = (float) str_replace(',', '.', $value);
            if ($score > $scale) {
                $errors[] = "Nilai di baris {$lineNumber} harus berada pada skala 0–{$scale}.";

                continue;
            }

            $scores[$nim] = round($score * (100 / $scale), 2);
        }

        if ($errors !== [] || $scores === []) {
            throw ValidationException::withMessages(['score_rows' => $errors ?: ['Tempel setidaknya satu baris NIM dan nilai.']]);
        }

        return $scores;
    }
}
