<?php

namespace Tests\Feature;

use App\Filament\Resources\Registrations\Pages\ListRegistrations;
use App\Filament\Resources\Registrations\RegistrationResource;
use App\Filament\Resources\Registrations\Tables\RegistrationsTable;
use App\Models\Period;
use App\Models\Registration;
use App\Models\Schedule;
use App\Models\Subject;
use App\Models\Task;
use App\Models\TaskDetail;
use App\Models\User;
use App\Services\CpmkGradingService;
use App\Services\RegistrationExportService;
use App\Services\RegistrationGradeService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;
use ZipArchive;

class RegistrationResourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_grade_reference_uses_exact_lower_thresholds_without_rounding(): void
    {
        $grades = app(RegistrationGradeService::class);

        foreach ([
            [100, 'A'], [85, 'A'], [84.99, 'AB'], [80, 'AB'], [79.9, 'B'], [75, 'B'],
            [74.9, 'BC'], [65, 'BC'], [64.9, 'C'], [55, 'C'], [54.9, 'CD'], [45, 'CD'],
            [44.9, 'D'], [40, 'D'], [39.99, 'E'], [0, 'E'],
        ] as [$score, $letter]) {
            $this->assertSame($letter, $grades->letter($score));
        }
    }

    public function test_superadmin_can_apply_the_reference_to_total_score_or_an_entered_score(): void
    {
        $superadmin = User::query()->findOrFail(1);
        $student = User::factory()->create(['role_id' => 3]);
        [$registration] = $this->createRegistrationsForDifferentPeriods($student, $superadmin);
        $task = Task::query()->create(['schedule_id' => $registration->schedule_id, 'name' => 'Graded task']);
        TaskDetail::query()->create([
            'task_id' => $task->id,
            'user_id' => $student->id,
            'score' => 48,
            'document_link' => '',
        ]);
        $action = TestAction::make('applyGradeReference')->table($registration);

        $this->actingAs($student);
        Livewire::test(ListRegistrations::class)->assertActionHidden($action);

        $this->actingAs($superadmin);
        Livewire::test(ListRegistrations::class)
            ->mountAction($action)
            ->assertActionDataSet(['numeric_score' => '48,0'])
            ->callMountedAction()
            ->assertHasNoActionErrors();
        $this->assertSame('CD', $registration->refresh()->grade);

        Livewire::test(ListRegistrations::class)
            ->callAction($action, data: ['numeric_score' => '84,9'])
            ->assertHasNoActionErrors();
        $this->assertSame('AB', $registration->refresh()->grade);

        Livewire::test(ListRegistrations::class)
            ->callAction($action, data: ['numeric_score' => '100,1'])
            ->assertHasActionErrors(['numeric_score']);
        $this->assertSame('AB', $registration->refresh()->grade);
    }

    public function test_grade_reference_suggests_the_finalized_cpmk_score_when_available(): void
    {
        $superadmin = User::query()->findOrFail(1);
        $student = User::factory()->create(['role_id' => 3]);
        [$registration] = $this->createRegistrationsForDifferentPeriods($student, $superadmin);
        $grading = app(CpmkGradingService::class);
        $grading->configure($superadmin, $registration->schedule, [
            'outcomes' => [[
                'code' => 'CPMK1',
                'weight' => 100,
                'assessments' => [['name' => 'Asesmen', 'lecturer_weight' => 100, 'assistant_weight' => 0]],
            ]],
        ]);
        $plan = $registration->schedule->cpmkPlan()->firstOrFail();
        $assessment = $plan->outcomes[0]['assessments'][0];
        $grading->saveScores($superadmin, $plan, $student->id, [$assessment['key'] => ['lecturer' => 78]]);
        $grading->finalize($superadmin, $plan);
        $this->actingAs($superadmin);

        Livewire::test(ListRegistrations::class)
            ->mountAction(TestAction::make('applyGradeReference')->table($registration))
            ->assertActionDataSet(['numeric_score' => '78,0'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame('B', $registration->refresh()->grade);
    }

    public function test_superadmin_only_sees_registrations_from_the_default_period(): void
    {
        $superadmin = User::query()->findOrFail(1);
        $student = User::factory()->create(['role_id' => 3]);

        $this->actingAs($superadmin);

        [$defaultRegistration, $nonDefaultRegistration] = $this->createRegistrationsForDifferentPeriods($student, $superadmin);

        $visibleIds = RegistrationResource::getEloquentQuery()
            ->pluck('id')
            ->all();

        $this->assertContains($defaultRegistration->id, $visibleIds);
        $this->assertNotContains($nonDefaultRegistration->id, $visibleIds);
    }

    public function test_regular_user_only_sees_their_own_registrations_from_the_default_period(): void
    {
        $user = User::factory()->create(['role_id' => 3]);
        $otherUser = User::factory()->create(['role_id' => 3]);
        $superadmin = User::query()->findOrFail(1);

        $this->actingAs($user);

        $defaultPeriod = Period::query()->create([
            'name' => 'Global Default',
            'default' => 1,
        ]);

        $nonDefaultPeriod = Period::query()->create([
            'name' => 'Archived Period',
            'default' => 0,
        ]);

        $ownDefaultRegistration = $this->createRegistration($user, $defaultPeriod, $superadmin);
        $ownNonDefaultRegistration = $this->createRegistration($user, $nonDefaultPeriod, $superadmin);
        $otherUsersDefaultRegistration = $this->createRegistration($otherUser, $defaultPeriod, $superadmin);

        $visibleIds = RegistrationResource::getEloquentQuery()
            ->pluck('id')
            ->all();

        $this->assertContains($ownDefaultRegistration->id, $visibleIds);
        $this->assertNotContains($ownNonDefaultRegistration->id, $visibleIds);
        $this->assertNotContains($otherUsersDefaultRegistration->id, $visibleIds);
    }

    public function test_subject_filter_options_only_include_subjects_from_the_default_period(): void
    {
        $superadmin = User::query()->findOrFail(1);

        $defaultPeriod = Period::query()->create([
            'name' => 'Current Period',
            'default' => 1,
        ]);

        $archivedPeriod = Period::query()->create([
            'name' => 'Archived Period',
            'default' => 0,
        ]);

        $currentSubject = Subject::query()->create([
            'user_id' => $superadmin->id,
            'code' => 'CURRENT',
            'name' => 'Current Subject',
        ]);

        $archivedSubject = Subject::query()->create([
            'user_id' => $superadmin->id,
            'code' => 'ARCHIVED',
            'name' => 'Archived Subject',
        ]);

        Schedule::query()->create([
            'user_id' => $superadmin->id,
            'period_id' => $defaultPeriod->id,
            'subject_id' => $currentSubject->id,
        ]);

        Schedule::query()->create([
            'user_id' => $superadmin->id,
            'period_id' => $archivedPeriod->id,
            'subject_id' => $archivedSubject->id,
        ]);

        $this->assertSame([
            $currentSubject->id => 'Current Subject',
        ], RegistrationsTable::getSubjectOptions());
    }

    public function test_registration_exports_are_sorted_by_shortened_student_email(): void
    {
        $superadmin = User::query()->findOrFail(1);
        $studentZeta = User::factory()->create([
            'role_id' => 3,
            'name' => 'Student Zeta',
            'email' => 'zeta@student.uksw.edu',
        ]);
        $studentAlpha = User::factory()->create([
            'role_id' => 3,
            'name' => 'Student Alpha',
            'email' => 'alpha@student.uksw.edu',
        ]);

        $period = Period::query()->create([
            'name' => 'Current Period',
            'default' => 1,
        ]);
        $subject = Subject::query()->create([
            'user_id' => $superadmin->id,
            'code' => 'EXPORT',
            'name' => 'Export Subject',
        ]);
        $schedule = Schedule::query()->create([
            'user_id' => $superadmin->id,
            'period_id' => $period->id,
            'subject_id' => $subject->id,
            'note' => 'Monday',
        ]);

        $taskOne = Task::query()->create([
            'user_id' => $superadmin->id,
            'schedule_id' => $schedule->id,
            'name' => 'Task One',
            'percentage' => 50,
            'index' => 1,
        ]);
        Task::query()->create([
            'user_id' => $superadmin->id,
            'schedule_id' => $schedule->id,
            'name' => 'Task Two',
            'percentage' => 50,
            'index' => 2,
        ]);

        foreach ([$studentZeta, $studentAlpha] as $student) {
            Registration::query()->create([
                'user_id' => $superadmin->id,
                'student_user_id' => $student->id,
                'schedule_id' => $schedule->id,
                'grade' => 'A',
            ]);
        }

        TaskDetail::query()->create([
            'user_id' => $studentAlpha->id,
            'task_id' => $taskOne->id,
            'document_link' => 'https://example.com/submission',
            'score' => 88,
        ]);

        $service = app(RegistrationExportService::class);
        $query = Registration::query();
        $rows = $service->rows($query);

        $this->assertSame(['alpha', 'zeta'], $rows->pluck('email')->all());
        $this->assertSame('1 / 2', $rows->first()['submitted_tasks']);
        $this->assertSame(88.0, $rows->first()['total_score']);

        $pdfResponse = $service->downloadPdf($query);
        $this->assertSame('application/pdf', $pdfResponse->headers->get('content-type'));

        ob_start();
        $pdfResponse->sendContent();
        $pdfContent = ob_get_clean();

        $this->assertStringStartsWith('%PDF-', $pdfContent);

        $excelResponse = $service->downloadExcel($query);
        $excelPath = $excelResponse->getFile()->getPathname();
        $zip = new ZipArchive;

        $this->assertTrue($zip->open($excelPath) === true);
        $this->assertNotFalse($zip->locateName('xl/workbook.xml'));

        $zip->close();
        unlink($excelPath);
    }

    public function test_pdf_export_action_uses_a_livewire_safe_file_download(): void
    {
        $superadmin = User::query()->findOrFail(1);
        $this->actingAs($superadmin);

        Period::query()->create([
            'name' => 'Current Period',
            'default' => 1,
        ]);

        Livewire::test(ListRegistrations::class)
            ->callTableAction('exportPdf')
            ->assertFileDownloaded(contentType: 'application/pdf');
    }

    /**
     * @return array{0: \App\Models\Registration, 1: \App\Models\Registration}
     */
    private function createRegistrationsForDifferentPeriods(User $student, User $creator): array
    {
        $defaultPeriod = Period::query()->create([
            'name' => "Default {$student->id}",
            'default' => 1,
        ]);

        $nonDefaultPeriod = Period::query()->create([
            'name' => "Non Default {$student->id}",
            'default' => 0,
        ]);

        $defaultRegistration = $this->createRegistration($student, $defaultPeriod, $creator);
        $nonDefaultRegistration = $this->createRegistration($student, $nonDefaultPeriod, $creator);

        return [$defaultRegistration, $nonDefaultRegistration];
    }

    private function createRegistration(User $student, Period $period, User $creator): Registration
    {
        $schedule = Schedule::query()->create([
            'user_id' => $creator->id,
            'period_id' => $period->id,
        ]);

        return Registration::query()->create([
            'user_id' => $creator->id,
            'student_user_id' => $student->id,
            'schedule_id' => $schedule->id,
            'grade' => 'A',
        ]);
    }
}
