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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use ZipArchive;

class CpmkGradingTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_graders_save_their_own_component_and_recap_distinguishes_zero_from_missing(): void
    {
        $schedule = $this->schedule();
        $superadmin = User::query()->findOrFail(1);
        $lecturer = User::factory()->create(['role_id' => 2]);
        $assistant = User::factory()->create(['role_id' => 3]);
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
            'lecturer_id' => $lecturer->id,
            'assistant_id' => $assistant->id,
            'outcomes' => app(CpmkPboTemplate::class)->outcomes($schedule),
        ]);
        $plan = $schedule->cpmkPlan()->firstOrFail();
        $other = User::factory()->create(['role_id' => 2]);
        $this->actingAs($other);
        $this->assertFalse(CpmkGrading::canAccess());
        $this->actingAs($assistant);
        $this->assertTrue(CpmkGrading::canAccess());

        $lecturerMarks = [];
        $assistantMarks = [];
        foreach ($plan->outcomes as $outcome) {
            foreach ($outcome['assessments'] as $assessment) {
                $lecturerMarks[$assessment['key']] = ['lecturer' => 80, 'assistant' => 45];
                $assistantMarks[$assessment['key']] = ['lecturer' => 1, 'assistant' => 90];
            }
        }

        Livewire::test(CpmkGrading::class)
            ->set('scheduleId', $schedule->id)
            ->set('studentId', $student->id)
            ->assertDontSee('Rekap nilai CPMK')
            ->set('grades', $assistantMarks)
            ->call('saveGrades')
            ->assertHasNoErrors();

        $row = $grading->recap($plan)->first();
        $this->assertSame(['lecturer' => null, 'assistant' => 90.0, 'combined' => null], $row['outcomes']['CPMKTC6132']);
        $this->assertNull($row['final']);

        $midterm = $plan->outcomes[1]['assessments'][2]['key'];
        $this->actingAs($lecturer);
        Livewire::test(CpmkGrading::class)
            ->set('scheduleId', $schedule->id)
            ->set('studentId', $student->id)
            ->callAction('copyTaskScores')
            ->assertSet("grades.{$midterm}.lecturer", 77.0)
            ->assertDontSeeHtml('wire:model="grades.'.$midterm.'.assistant"')
            ->callAction('finalize')
            ->assertHasErrors('grading');
        $this->assertNull($plan->scores()->where('assessment_key', $midterm)->value('lecturer_score'));

        $firstKey = array_key_first($lecturerMarks);
        $lecturerMarks[$firstKey]['lecturer'] = 0;
        $grading->saveScores($lecturer, $plan, $student->id, $lecturerMarks);
        $row = $grading->recap($plan)->first();
        $this->assertSame(0.0, (float) $plan->scores()->where('assessment_key', $firstKey)->value('lecturer_score'));
        $this->assertSame(['lecturer' => 80.0, 'assistant' => 90.0, 'combined' => 82.5], $row['outcomes']['CPMKTC6132']);
        $this->assertSame(81.4, $row['final']);

        $grading->finalize($lecturer, $plan);
        $plan->refresh();
        $this->assertNotNull($plan->finalized_at);

        $response = app(CpmkExportService::class)->download($lecturer, $plan, $grading);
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
        $grading->saveScores($assistant, $plan, $student->id, $assistantMarks);
    }

    public function test_superadmin_configures_a_plan_from_the_page_and_invalid_weights_are_rejected(): void
    {
        $schedule = $this->schedule();
        $superadmin = User::query()->findOrFail(1);
        $this->actingAs($superadmin);

        Livewire::test(CpmkGrading::class)
            ->set('scheduleId', $schedule->id)
            ->callAction('configure')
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
