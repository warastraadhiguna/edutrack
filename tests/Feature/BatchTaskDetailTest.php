<?php

namespace Tests\Feature;

use App\Filament\Resources\TaskDetails\Pages\ListTaskDetails;
use App\Models\Period;
use App\Models\Registration;
use App\Models\Schedule;
use App\Models\Task;
use App\Models\TaskDetail;
use App\Models\User;
use App\Services\BatchTaskDetailService;
use App\Services\TaskSubmissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class BatchTaskDetailTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_can_record_a_single_student_or_a_batch_without_overwriting_submissions(): void
    {
        $superadmin = User::query()->findOrFail(1);
        $this->actingAs($superadmin);
        $task = $this->task('Asistensi tanpa pengumpulan daring', active: true);
        $students = User::factory()->count(3)->create(['role_id' => 3]);
        foreach ($students as $student) {
            Registration::query()->create(['schedule_id' => $task->schedule_id, 'student_user_id' => $student->id]);
        }

        $existing = TaskDetail::query()->create([
            'task_id' => $task->id,
            'user_id' => $students[0]->id,
            'document_link' => 'https://drive.google.com/file/d/submitted/view',
            'score' => 91,
        ]);
        $data = [
            'schedule_id' => $task->schedule_id,
            'task_id' => $task->id,
            'student_ids' => $students->modelKeys(),
        ];

        Livewire::test(ListTaskDetails::class)
            ->assertActionVisible('createForStudents')
            ->callAction('createForStudents', data: $data)
            ->assertHasNoActionErrors();

        $this->assertDatabaseCount('task_details', 3);
        $this->assertDatabaseHas('task_details', [
            'task_id' => $task->id,
            'user_id' => $students[1]->id,
            'document_link' => '',
            'score' => 0,
        ]);
        $this->assertEquals(91, $existing->refresh()->score);
        $this->assertSame('https://drive.google.com/file/d/submitted/view', $existing->document_link);
        $this->assertCount(3, app(TaskSubmissionService::class)->students($task)['submitted']);
        $this->assertSame(['created' => 0, 'skipped' => 3], app(BatchTaskDetailService::class)->create($superadmin, $data));

        $otherTask = Task::query()->create(['schedule_id' => $task->schedule_id, 'name' => 'Asistensi lanjutan']);
        $result = app(BatchTaskDetailService::class)->create($superadmin, [
            ...$data,
            'task_id' => $otherTask->id,
            'student_ids' => [$students[2]->id],
            'document_link' => 'https://docs.google.com/document/d/asistensi/edit',
        ]);
        $this->assertSame(['created' => 1, 'skipped' => 0], $result);
        $this->assertDatabaseHas('task_details', [
            'task_id' => $otherTask->id,
            'user_id' => $students[2]->id,
            'document_link' => 'https://docs.google.com/document/d/asistensi/edit',
        ]);
    }

    public function test_batch_rejects_outside_enrollments_and_archived_tasks(): void
    {
        $superadmin = User::query()->findOrFail(1);
        $task = $this->task('Asistensi aktif', active: true);
        $archived = $this->task('Asistensi arsip', active: false);
        $student = User::factory()->create(['role_id' => 3]);
        $other = User::factory()->create(['role_id' => 3]);
        Registration::query()->create(['schedule_id' => $task->schedule_id, 'student_user_id' => $student->id]);
        Registration::query()->create(['schedule_id' => $archived->schedule_id, 'student_user_id' => $other->id]);
        $batch = app(BatchTaskDetailService::class);

        foreach ([
            ['student_ids', $task, [$student->id, $other->id]],
            ['task_id', $archived, [$other->id]],
        ] as [$field, $selectedTask, $selectedStudents]) {
            try {
                $batch->create($superadmin, [
                    'schedule_id' => $selectedTask->schedule_id,
                    'task_id' => $selectedTask->id,
                    'student_ids' => $selectedStudents,
                ]);
                $this->fail('An invalid batch was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }

        $this->assertDatabaseEmpty('task_details');
    }

    public function test_regular_admin_cannot_create_for_students(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $this->actingAs($admin);

        Livewire::test(ListTaskDetails::class)->assertActionHidden('createForStudents');

        $this->expectException(AuthorizationException::class);
        app(BatchTaskDetailService::class)->create($admin, []);
    }

    private function task(string $name, bool $active): Task
    {
        $period = Period::query()->create(['name' => $name, 'default' => $active]);
        $schedule = Schedule::query()->create(['period_id' => $period->id]);

        return Task::query()->create(['schedule_id' => $schedule->id, 'name' => $name, 'index' => 0]);
    }
}
