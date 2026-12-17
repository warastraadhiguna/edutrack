<?php

namespace Tests\Feature;

use App\Filament\Pages\CpmkGrading;
use App\Models\Period;
use App\Models\Registration;
use App\Models\Schedule;
use App\Models\Subject;
use App\Models\Task;
use App\Models\TaskDetail;
use App\Models\User;
use App\Services\CpmkExportService;
use App\Services\CpmkGradingService;
use App\Services\CpmkPboTemplate;
use App\Services\CpmkTaskMapping;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use ZipArchive;

class CpmkGradingTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_task_can_split_its_points_between_two_cpmk(): void
    {
        $schedule = $this->schedule();
        $admin = User::query()->findOrFail(1);
        $student = User::factory()->create(['role_id' => 3]);
        $task = Task::query()->create(['schedule_id' => $schedule->id, 'name' => 'Proyek bersama', 'percentage' => 20]);
        Registration::query()->create(['schedule_id' => $schedule->id, 'student_user_id' => $student->id]);
        $detail = TaskDetail::query()->create([
            'task_id' => $task->id, 'user_id' => $student->id, 'score' => 16, 'document_link' => '',
        ]);

        $assessment = ['name' => 'Proyek', 'lecturer_weight' => 12, 'assistant_weight' => 0, 'task_ids' => [$task->id]];
        $outcomes = [
            ['code' => 'CPMK1', 'weight' => 12, 'assessments' => [$assessment]],
            ['code' => 'CPMK2', 'weight' => 8, 'assessments' => [[...$assessment, 'lecturer_weight' => 8]]],
            ['code' => 'CPMK3', 'weight' => 80, 'assessments' => [['name' => 'Tugas lain', 'lecturer_weight' => 80, 'assistant_weight' => 0]]],
        ];
        $grading = app(CpmkGradingService::class);
        $grading->configure($admin, $schedule, ['outcomes' => $outcomes]);
        $plan = $schedule->cpmkPlan()->firstOrFail();
        $this->assertSame(['CPMK1', 'CPMK2'], $plan->codesForTask($task->id));
        $preview = $grading->recap($plan, includeTaskPreview: true)->first();
        $this->assertSame(9.6, $preview['weighted_outcomes']['CPMK1']['combined']);
        $this->assertSame(6.4, $preview['weighted_outcomes']['CPMK2']['combined']);
        $this->assertSame(2, $grading->copyMappedTaskScores($admin, $plan, 'lecturer', 'points'));

        $otherKey = $plan->outcomes[2]['assessments'][0]['key'];
        $grading->saveScores($admin, $plan, $student->id, [$otherKey => ['lecturer' => 100]]);
        $this->assertSame(96.0, $grading->recap($plan)->first()['final']);

        $detail->update(['score' => 80]);
        $normalized = $grading->mappedTaskScores($plan, 'lecturer', [$student->id])->get($student->id);
        foreach (array_slice($plan->outcomes, 0, 2) as $outcome) {
            $this->assertSame(80.0, $normalized->get($outcome['assessments'][0]['key']));
        }
    }

    public function test_shared_task_allocations_must_add_up_to_its_original_weight(): void
    {
        $schedule = $this->schedule();
        $schedule->subject()->update(['code' => 'TC719']);
        $admin = User::query()->findOrFail(1);
        $task = Task::query()->create(['schedule_id' => $schedule->id, 'name' => 'Proyek bersama', 'percentage' => 20]);
        $assessment = ['name' => 'Proyek', 'lecturer_weight' => 12, 'assistant_weight' => 0, 'task_ids' => [$task->id]];

        $outcomes = [
            ['code' => 'CPMK1', 'weight' => 12, 'assessments' => [$assessment]],
            ['code' => 'CPMK2', 'weight' => 10, 'assessments' => [[...$assessment, 'lecturer_weight' => 10]]],
            ['code' => 'CPMK3', 'weight' => 78, 'assessments' => [['name' => 'Tugas lain', 'lecturer_weight' => 78, 'assistant_weight' => 0, 'task_ids' => []]]],
        ];

        $this->actingAs($admin);
        $page = Livewire::test(CpmkGrading::class)
            ->set('scheduleId', $schedule->id)
            ->callAction('configure', data: ['outcomes' => $outcomes]);

        $this->assertSame(
            'Untuk membagi Proyek bersama antar-CPMK, gunakan satu tugas dan satu komponen berbobot per asesmen. Total bobot bagiannya harus sama dengan persentase tugas (20%).',
            $page->instance()->getErrorBag()->first('mountedActions.0.data.outcomes'),
        );
        $this->assertFalse($schedule->cpmkPlan()->exists());
    }

    public function test_multiple_weighted_tasks_can_fill_both_components_of_one_assessment(): void
    {
        $schedule = $this->schedule();
        $admin = User::query()->findOrFail(1);
        $this->actingAs($admin);
        $student = User::factory()->create(['role_id' => 3, 'name' => 'Zeta', 'email' => '672025001@student.uksw.edu']);
        $missing = User::factory()->create(['role_id' => 3, 'name' => 'Alfa', 'email' => '672025002@student.uksw.edu']);
        foreach ([$student, $missing] as $participant) {
            Registration::query()->create(['schedule_id' => $schedule->id, 'student_user_id' => $participant->id]);
        }

        $tasks = [];
        foreach ([
            ['Tugas 1', 30, 25],
            ['Tugas 2', 40, 35],
            ['Asistensi A', 10, 8.8],
            ['Asistensi B', 20, 17],
        ] as [$name, $weight, $score]) {
            $task = Task::query()->create(['schedule_id' => $schedule->id, 'name' => $name, 'percentage' => $weight]);
            $tasks[] = $task->id;
            TaskDetail::query()->create(['task_id' => $task->id, 'user_id' => $student->id, 'score' => $score, 'document_link' => '']);
        }
        TaskDetail::query()->create(['task_id' => $tasks[0], 'user_id' => $missing->id, 'score' => 0, 'document_link' => '']);
        TaskDetail::query()->create(['task_id' => $tasks[1], 'user_id' => $missing->id, 'score' => 35, 'document_link' => '']);

        $assessment = ['name' => 'Asesmen gabungan', 'lecturer_weight' => 70, 'assistant_weight' => 30, 'task_ids' => $tasks];
        $legacyOutcomes = [['code' => 'CPMK1', 'weight' => 100, 'assessments' => [$assessment]]];
        $grading = app(CpmkGradingService::class);
        $grading->configure($admin, $schedule, ['outcomes' => $legacyOutcomes]);
        $plan = $schedule->cpmkPlan()->firstOrFail();
        $key = $plan->outcomes[0]['assessments'][0]['key'];
        $mapping = app(CpmkTaskMapping::class);
        $this->assertSame(array_slice($tasks, 0, 2), $mapping->sources($plan, 'lecturer', 'points', false)->get($key)['tasks']->keys()->all());
        $this->assertSame(array_slice($tasks, 2), $mapping->sources($plan, 'assistant', 'score', false)->get($key)['tasks']->keys()->all());
        $this->assertEquals(86, $grading->mappedTaskScores($plan, 'assistant', [$student->id], 'points')->get($student->id)->get($key));

        $preview = $grading->recap($plan, includeTaskPreview: true)->keyBy('student.id');
        $this->assertSame(85.8, $preview[$student->id]['final']);
        $this->assertTrue($preview[$student->id]['uses_task_preview']);
        $this->assertNull($grading->recap($plan)->keyBy('student.id')[$student->id]['final']);
        $this->assertSame(0, $plan->scores()->count());

        Livewire::test(CpmkGrading::class)->set('scheduleId', $schedule->id)
            ->assertSee('Pratinjau dihitung dari poin tugas terkait')
            ->assertSeeHtmlInOrder(['<td class="p-2 tabular-nums">672025001</td>', '<td class="p-2 tabular-nums">672025002</td>'])
            ->assertSeeHtml('data-cpmk-clipboard="'.e(json_encode("NIM\tNilaiCPMK\n672025001\t85.8\n672025002\t")).'"')
            ->assertSeeHtml('data-cpmk-clipboard="'.e(json_encode("NIM\tGrade\n672025001\tA\n672025002\t")).'"')
            ->mountAction('copyClassTaskScores')
            ->assertActionDataSet(['component' => 'both', 'mode' => 'points'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $rows = $grading->recap($plan->refresh())->keyBy('student.id');
        $this->assertSame(['lecturer' => 85.71, 'assistant' => 86.0, 'combined' => 85.8], $rows[$student->id]['outcomes']['CPMK1']);
        $this->assertSame(50.0, $rows[$missing->id]['outcomes']['CPMK1']['lecturer']);
        $this->assertNull($rows[$missing->id]['final']);
        $this->assertFalse($rows[$student->id]['uses_task_preview']);
        $this->assertDatabaseHas('task_details', ['task_id' => $tasks[2], 'user_id' => $student->id, 'score' => 8.8]);
    }

    public function test_configuration_shows_one_task_picker_and_preserves_previous_role_mappings_on_save(): void
    {
        $schedule = $this->schedule();
        $admin = User::query()->findOrFail(1);
        $this->actingAs($admin);
        $lecturer = Task::query()->create(['schedule_id' => $schedule->id, 'name' => 'Latihan Java', 'percentage' => 70]);
        $assistant = Task::query()->create(['schedule_id' => $schedule->id, 'name' => 'Penilaian pendamping', 'percentage' => 30]);
        $grading = app(CpmkGradingService::class);
        $grading->configure($admin, $schedule, ['outcomes' => [[
            'code' => 'CPMK1',
            'weight' => 100,
            'assessments' => [[
                'name' => 'Proyek',
                'lecturer_weight' => 70,
                'assistant_weight' => 30,
                'lecturer_task_ids' => [$lecturer->id],
                'assistant_task_ids' => [$assistant->id],
            ]],
        ]]]);

        $page = Livewire::test(CpmkGrading::class)
            ->set('scheduleId', $schedule->id)
            ->mountAction('configure')
            ->assertActionMounted('configure');
        $instance = $page->instance();
        $names = collect($instance->getSchema($instance->getMountedActionSchemaName())->getFlatFields())
            ->map(fn ($field): string => $field->getName())->values()->all();
        $this->assertContains('task_ids', $names);
        $this->assertNotContains('lecturer_task_ids', $names);
        $this->assertNotContains('assistant_task_ids', $names);

        $page->callMountedAction()->assertHasNoActionErrors();

        $plan = $schedule->cpmkPlan()->firstOrFail();
        $saved = $plan->outcomes[0]['assessments'][0];
        $this->assertSame([$lecturer->id, $assistant->id], $saved['task_ids']);
        $this->assertSame([$lecturer->id], $saved['lecturer_task_ids']);
        $this->assertSame([$assistant->id], $saved['assistant_task_ids']);
    }

    public function test_class_copy_fills_only_the_chosen_component_without_using_registration_grades(): void
    {
        $schedule = $this->schedule();
        $superadmin = User::query()->findOrFail(1);
        $this->actingAs($superadmin);
        $students = User::factory()->count(3)->create(['role_id' => 3]);
        $task = Task::query()->create(['schedule_id' => $schedule->id, 'name' => 'Asistensi']);
        foreach ([85, 90, 0] as $index => $score) {
            Registration::query()->create(['schedule_id' => $schedule->id, 'student_user_id' => $students[$index]->id, 'grade' => 'A']);
            TaskDetail::query()->create([
                'task_id' => $task->id,
                'user_id' => $students[$index]->id,
                'score' => $score,
                'document_link' => '',
            ]);
        }

        $grading = app(CpmkGradingService::class);
        $grading->configure($superadmin, $schedule, ['outcomes' => [[
            'code' => 'CPMK1',
            'weight' => 100,
            'assessments' => [[
                'name' => 'Asistensi',
                'lecturer_weight' => 70,
                'assistant_weight' => 30,
                'task_ids' => [$task->id],
            ]],
        ]]]);
        $plan = $schedule->cpmkPlan()->firstOrFail();
        $key = $plan->outcomes[0]['assessments'][0]['key'];
        $grading->saveScores($superadmin, $plan, $students[0]->id, [$key => ['assistant' => 0]]);
        $grading->saveScores($superadmin, $plan, $students[1]->id, [$key => ['lecturer' => 80]]);

        Livewire::test(CpmkGrading::class)
            ->set('scheduleId', $schedule->id)
            ->assertSee('Belum lengkap')
            ->assertSee('Grade di Registrations bisa berasal dari Total Score atau input manual.')
            ->callAction('copyClassTaskScores', data: ['component' => 'assistant'])
            ->assertHasNoActionErrors();

        $scores = $plan->scores()->get()->keyBy('student_user_id');
        $this->assertEquals(0, $scores[$students[0]->id]->assistant_score);
        $this->assertNull($scores[$students[0]->id]->lecturer_score);
        $this->assertEquals(90, $scores[$students[1]->id]->assistant_score);
        $this->assertEquals(80, $scores[$students[1]->id]->lecturer_score);
        $this->assertFalse($scores->has($students[2]->id));
        $this->assertSame(0, $grading->copyMappedTaskScores($superadmin, $plan, 'assistant'));
        $this->assertSame(83.0, $grading->recap($plan)->firstWhere('student.id', $students[1]->id)['final']);
    }

    public function test_pbo_template_matches_the_rps_and_the_schedules_own_tasks(): void
    {
        $schedule = $this->schedule();
        $task = Task::query()->create(['schedule_id' => $schedule->id, 'name' => 'Tugas8-tts']);
        Task::query()->create(['schedule_id' => $this->schedule()->id, 'name' => 'Tugas8-other']);

        $outcomes = app(CpmkPboTemplate::class)->outcomes($schedule);

        $this->assertSame(['CPMKTC6131', 'CPMKTC6132', 'CPMKTC6133', 'CPMKTC6134'], array_column($outcomes, 'code'));
        $this->assertSame([22, 32, 13, 33], array_column($outcomes, 'weight'));
        $this->assertSame([13, 24, 9, 24], array_map(fn (array $outcome) => array_sum(array_column($outcome['assessments'], 'lecturer_weight')), $outcomes));
        $this->assertSame([9, 8, 4, 9], array_map(fn (array $outcome) => array_sum(array_column($outcome['assessments'], 'assistant_weight')), $outcomes));
        $this->assertSame([$task->id], $outcomes[1]['assessments'][2]['task_ids']);
    }

    public function test_admin_grades_both_components_without_an_assignment_and_recap_distinguishes_zero_from_missing(): void
    {
        $schedule = $this->schedule();
        $schedule->update(['grade_reference' => [
            ['grade' => 'A', 'minimum' => 81.4],
            ['grade' => 'E', 'minimum' => 0],
        ]]);
        $superadmin = User::query()->findOrFail(1);
        $admin = User::factory()->create(['role_id' => 2]);
        $student = User::factory()->create(['role_id' => 3, 'email' => '672025001@student.uksw.edu']);
        Registration::query()->create(['schedule_id' => $schedule->id, 'student_user_id' => $student->id]);
        $task = Task::query()->create(['schedule_id' => $schedule->id, 'name' => 'Tugas8-tts']);
        TaskDetail::query()->create([
            'task_id' => $task->id,
            'user_id' => $student->id,
            'document_link' => 'https://drive.google.com/file/d/midterm/view',
            'score' => 77,
        ]);
        $grading = app(CpmkGradingService::class);
        $grading->configure($superadmin, $schedule, [
            'outcomes' => app(CpmkPboTemplate::class)->outcomes($schedule),
        ]);
        $plan = $schedule->cpmkPlan()->firstOrFail();
        $this->actingAs($student);
        $this->assertFalse(CpmkGrading::canAccess());
        $this->actingAs($admin);
        $this->assertTrue(CpmkGrading::canAccess());

        $lecturerMarks = [];
        $assistantMarks = [];
        foreach ($plan->outcomes as $outcome) {
            foreach ($outcome['assessments'] as $assessment) {
                $lecturerMarks[$assessment['key']] = ['lecturer' => 80];
                $assistantMarks[$assessment['key']] = ['assistant' => 90];
            }
        }

        $clipboardRows = "NIM\tNilaiCPMK\n672025001\t";

        Livewire::test(CpmkGrading::class)
            ->set('scheduleId', $schedule->id)
            ->set('studentId', $student->id)
            ->assertSee('Rekap nilai CPMK')
            ->assertSee('Perkiraan grade')
            ->assertSeeHtml('<td class="p-2 font-medium">—</td>')
            ->assertSeeHtml('data-cpmk-clipboard="'.e(json_encode($clipboardRows)).'"')
            ->assertDontSee('Atur CPMK')
            ->set('grades', $assistantMarks)
            ->call('saveGrades')
            ->assertHasNoErrors();

        $row = $grading->recap($plan)->first();
        $this->assertSame(['lecturer' => null, 'assistant' => 90.0, 'combined' => null], $row['outcomes']['CPMKTC6132']);
        $this->assertNull($row['final']);

        $midterm = $plan->outcomes[1]['assessments'][2]['key'];
        Livewire::test(CpmkGrading::class)
            ->set('scheduleId', $schedule->id)
            ->set('studentId', $student->id)
            ->callAction('copyTaskScores')
            ->assertSet("grades.{$midterm}.lecturer", 77.0)
            ->assertSeeHtml('wire:model="grades.'.$midterm.'.assistant"')
            ->callAction('finalize')
            ->assertHasErrors('grading');
        $this->assertNull($plan->scores()->where('assessment_key', $midterm)->value('lecturer_score'));

        $firstKey = array_key_first($lecturerMarks);
        $lecturerMarks[$firstKey]['lecturer'] = 0;
        $grading->saveScores($admin, $plan, $student->id, $lecturerMarks);
        $row = $grading->recap($plan)->first();
        $this->assertSame(0.0, (float) $plan->scores()->where('assessment_key', $firstKey)->value('lecturer_score'));
        $this->assertSame(['lecturer' => 80.0, 'assistant' => 90.0, 'combined' => 82.5], $row['outcomes']['CPMKTC6132']);
        $this->assertSame(['lecturer' => 19.2, 'assistant' => 7.2, 'combined' => 26.4], $row['weighted_outcomes']['CPMKTC6132']);
        $this->assertSame(81.4, $row['final']);

        Livewire::test(CpmkGrading::class)
            ->set('scheduleId', $schedule->id)
            ->assertSeeHtml('<td class="p-2 tabular-nums">672025001</td>')
            ->assertSee('Salin NIM dan nilai CPMKTC6132')
            ->assertSeeHtml('data-cpmk-clipboard="'.e(json_encode($clipboardRows.'82.5')).'"')
            ->assertSeeHtml('<strong>26,40</strong>')
            ->assertSeeHtml('<td class="p-2 font-medium">A</td>')
            ->assertSee('Salin NIM dan perkiraan grade')
            ->assertSeeHtml('data-cpmk-clipboard="'.e(json_encode("NIM\tGrade\n672025001\tA")).'"')
            ->assertSee('Dosen 19,20 · Asisten 7,20')
            ->assertSee('81,40');

        $grading->finalize($admin, $plan);
        $plan->refresh();
        $this->assertNotNull($plan->finalized_at);

        $response = app(CpmkExportService::class)->download($admin, $plan, $grading);
        $path = $response->getFile()->getPathname();
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();
            $this->assertStringContainsString('CPMKTC6132', $sheet);
            $this->assertStringContainsString('82.5', $sheet);
            $this->assertStringContainsString('672025001', $sheet);
        } finally {
            unlink($path);
        }

        $this->expectException(HttpException::class);
        $grading->saveScores($admin, $plan, $student->id, $assistantMarks);
    }

    public function test_superadmin_configures_a_plan_from_the_page_and_invalid_weights_are_rejected(): void
    {
        $schedule = $this->schedule();
        $superadmin = User::query()->findOrFail(1);
        $this->actingAs($superadmin);

        Livewire::test(CpmkGrading::class)
            ->set('scheduleId', $schedule->id)
            ->mountAction('configure')
            ->assertDontSeeHtml('.lecturer_id')
            ->assertDontSeeHtml('.assistant_id')
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSee('Rekap nilai CPMK');

        $this->assertCount(4, $schedule->cpmkPlan()->firstOrFail()->outcomes);

        $outcomes = app(CpmkPboTemplate::class)->outcomes($schedule);
        $outcomes[0]['weight'] = 23;

        $this->expectException(ValidationException::class);
        app(CpmkGradingService::class)->configure($superadmin, $schedule, ['outcomes' => $outcomes]);
    }

    public function test_cpmk_page_lists_and_opens_only_schedules_from_the_active_period(): void
    {
        $activeSchedule = $this->schedule();
        $pastPeriod = Period::query()->create(['name' => 'Semester arsip']);
        $pastSchedule = Schedule::query()->create([
            'subject_id' => $activeSchedule->subject_id,
            'period_id' => $pastPeriod->id,
        ]);

        $this->actingAs(User::query()->findOrFail(1));

        $page = Livewire::test(CpmkGrading::class)
            ->assertSee('Semester 1 2026/2027')
            ->assertDontSee('Semester arsip')
            ->set('scheduleId', $pastSchedule->id)
            ->assertDontSee('Atur CPMK');

        $this->assertNull($page->instance()->schedule());
    }

    private function schedule(): Schedule
    {
        $subject = Subject::query()->firstOrCreate(['code' => 'TC613B'], ['name' => 'Pemrograman Berorientasi Obyek']);
        $period = Period::query()->firstOrCreate(['name' => 'Semester 1 2026/2027'], ['default' => true]);

        return Schedule::query()->create(['subject_id' => $subject->id, 'period_id' => $period->id]);
    }
}
