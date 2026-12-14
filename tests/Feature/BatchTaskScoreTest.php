<?php

namespace Tests\Feature;

use App\Filament\Resources\TaskDetails\Pages\ListTaskDetails;
use App\Models\Period;
use App\Models\Registration;
use App\Models\Schedule;
use App\Models\Task;
use App\Models\TaskDetail;
use App\Models\User;
use App\Services\BatchTaskScoreService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class BatchTaskScoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_previews_and_imports_excel_scores_without_changing_document_links(): void
    {
        [$task, $student, $other] = $this->classWithStudents();
        $superadmin = User::query()->findOrFail(1);
        $this->actingAs($superadmin);
        $detail = $this->detail($task, $student);
        $otherDetail = $this->detail($task, $other);
        $data = [
            'schedule_id' => $task->schedule_id,
            'task_id' => $task->id,
            'scale' => '10',
            'score_rows' => "NIM\tCPMK1\r\n00123\t9,0\r\n00456\t8,8",
        ];

        $page = Livewire::test(ListTaskDetails::class)
            ->assertActionVisible('importScores')
            ->mountAction('importScores')
            ->assertActionMounted('importScores')
            ->setActionData($data)
            ->assertActionDataSet($data)
            ->call('callSchemaComponentMethod', 'mountedActionSchema0.task-score-import', 'nextStep', ['currentStepIndex' => 0])
            ->assertDispatched('next-wizard-step', key: 'mountedActionSchema0.task-score-import');

        $wizard = $page->instance()->getSchemaComponent('mountedActionSchema0.task-score-import');
        $preview = $wizard->getChildSchema()->getComponents()[1]->getChildSchema()->toHtml();
        $this->assertStringContainsString('Perbarui nilai', $preview);
        $this->assertStringContainsString(e($student->name), $preview);
        $this->assertStringContainsString('>88<', $preview);

        $page->callMountedAction()->assertHasNoActionErrors();

        $this->assertEquals(90, $detail->refresh()->score);
        $this->assertEquals(88, $otherDetail->refresh()->score);
        $this->assertSame('https://drive.google.com/file/d/existing/view', $detail->document_link);

        $result = app(BatchTaskScoreService::class)->import($superadmin, $data);
        $this->assertSame(['updated' => 0, 'created' => 0, 'skipped' => 0, 'unchanged' => 2], $result);
    }

    public function test_import_only_creates_missing_details_when_selected_and_accepts_an_explicit_zero(): void
    {
        [$task, $student, $other] = $this->classWithStudents();
        $this->detail($task, $student);
        $superadmin = User::query()->findOrFail(1);
        $service = app(BatchTaskScoreService::class);
        $data = [
            'schedule_id' => $task->schedule_id,
            'task_id' => $task->id,
            'scale' => 100,
            'score_rows' => "00123;0\n00456;95.25",
        ];

        $this->assertSame(['updated' => 1, 'created' => 0, 'skipped' => 1, 'unchanged' => 0], $service->import($superadmin, $data));
        $this->assertDatabaseHas('task_details', ['task_id' => $task->id, 'user_id' => $student->id, 'score' => 0]);
        $this->assertDatabaseMissing('task_details', ['task_id' => $task->id, 'user_id' => $other->id]);

        $this->assertSame(['updated' => 0, 'created' => 1, 'skipped' => 0, 'unchanged' => 1],
            $service->import($superadmin, [...$data, 'create_missing' => true]));
        $this->assertDatabaseHas('task_details', [
            'task_id' => $task->id, 'user_id' => $other->id, 'score' => 95.25, 'document_link' => '',
        ]);
    }

    public function test_invalid_rows_reject_the_entire_import(): void
    {
        [$task, $student] = $this->classWithStudents();
        $detail = $this->detail($task, $student);
        $service = app(BatchTaskScoreService::class);
        $superadmin = User::query()->findOrFail(1);

        foreach ([
            "00123\t9\n00999\t8",
            "00123\t9\n00123\t8",
            "00123\t9\n00456\t11",
        ] as $rows) {
            try {
                $service->import($superadmin, [
                    'schedule_id' => $task->schedule_id,
                    'task_id' => $task->id,
                    'scale' => 10,
                    'score_rows' => $rows,
                ]);
                $this->fail('Invalid rows were accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('score_rows', $exception->errors());
            }

            $this->assertEquals(72, $detail->refresh()->score);
        }
    }

    public function test_regular_admin_cannot_preview_or_import_scores(): void
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $this->actingAs($admin);
        Livewire::test(ListTaskDetails::class)->assertActionHidden('importScores');

        $this->expectException(AuthorizationException::class);
        app(BatchTaskScoreService::class)->preview($admin, []);
    }

    private function classWithStudents(): array
    {
        $period = Period::query()->create(['name' => 'Periode aktif', 'default' => true]);
        $schedule = Schedule::query()->create(['period_id' => $period->id]);
        $task = Task::query()->create(['schedule_id' => $schedule->id, 'name' => 'Asistensi']);
        $student = User::factory()->create(['email' => '00123@student.uksw.edu']);
        $other = User::factory()->create(['email' => '00456@student.uksw.edu']);
        foreach ([$student, $other] as $member) {
            Registration::query()->create(['schedule_id' => $schedule->id, 'student_user_id' => $member->id]);
        }

        return [$task, $student, $other];
    }

    private function detail(Task $task, User $student): TaskDetail
    {
        return TaskDetail::query()->create([
            'task_id' => $task->id,
            'user_id' => $student->id,
            'document_link' => 'https://drive.google.com/file/d/existing/view',
            'score' => 72,
        ]);
    }
}
