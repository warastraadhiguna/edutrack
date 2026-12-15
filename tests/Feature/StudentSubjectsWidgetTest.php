<?php

namespace Tests\Feature;

use App\Filament\Widgets\StudentSubjectsWidget;
use App\Models\Period;
use App\Models\Registration;
use App\Models\Schedule;
use App\Models\Subject;
use App\Models\Task;
use App\Models\TaskDetail;
use App\Models\User;
use App\Services\CpmkGradingService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class StudentSubjectsWidgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_cpmk_details_show_only_the_students_weighted_scores_and_assessments(): void
    {
        $student = User::factory()->create(['role_id' => 3, 'name' => 'Mahasiswa Sendiri']);
        $other = User::factory()->create(['role_id' => 3, 'name' => 'Mahasiswa Lain']);
        $creator = User::query()->findOrFail(1);
        $period = Period::query()->create(['name' => '2026 Genap', 'default' => true]);
        $registration = $this->createRegistration($student, $creator, $period, 'Pemrograman');
        $otherRegistration = Registration::query()->create([
            'student_user_id' => $other->id,
            'schedule_id' => $registration->schedule_id,
            'grade' => 'B',
        ]);
        $tasks = [];

        foreach ([['Tugas Dosen', 60, 52, 10], ['Tugas Asistensi', 40, 35, 29]] as [$name, $weight, $ownScore, $otherScore]) {
            $task = Task::query()->create(['schedule_id' => $registration->schedule_id, 'name' => $name, 'percentage' => $weight]);
            $tasks[] = $task->id;
            foreach ([[$student, $ownScore], [$other, $otherScore]] as [$user, $score]) {
                TaskDetail::query()->create(['task_id' => $task->id, 'user_id' => $user->id, 'score' => $score, 'document_link' => '']);
            }
        }

        app(CpmkGradingService::class)->configure($creator, $registration->schedule, ['outcomes' => [[
            'code' => 'CPMK1',
            'weight' => 100,
            'assessments' => [[
                'name' => 'Proyek aplikasi',
                'lecturer_weight' => 60,
                'assistant_weight' => 40,
                'lecturer_task_ids' => [$tasks[0]],
                'assistant_task_ids' => [$tasks[1]],
            ]],
        ]]]);

        $this->actingAs($student);
        $action = TestAction::make('viewCpmk')->table($registration);
        $page = Livewire::test(StudentSubjectsWidget::class)
            ->assertCanSeeTableRecords([$registration])
            ->assertCanNotSeeTableRecords([$otherRegistration])
            ->assertActionVisible($action)
            ->mountAction($action)
            ->assertActionMounted($action);

        $html = $page->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('Nilai akhir 87,00', $html);
        $this->assertStringContainsString('Dosen 52,00 · Asisten 35,00', $html);
        $this->assertStringContainsString('Proyek aplikasi · Dosen 60% · Asisten 40%', $html);
        $this->assertStringContainsString('Pratinjau', $html);
        $this->assertStringNotContainsString('39,00', $html);
        $this->assertStringNotContainsString($other->name, $html);
        $this->assertNull($page->instance()->getTableRecord((string) $otherRegistration->id));
    }

    public function test_it_is_only_visible_for_role_user(): void
    {
        $student = User::factory()->create(['role_id' => 3]);
        $superadmin = User::query()->findOrFail(1);

        $this->actingAs($student);
        $this->assertTrue(StudentSubjectsWidget::canView());

        $this->actingAs($superadmin);
        $this->assertFalse(StudentSubjectsWidget::canView());
    }

    public function test_it_only_returns_subjects_taken_by_the_logged_in_student(): void
    {
        $student = User::factory()->create(['role_id' => 3]);
        $otherStudent = User::factory()->create(['role_id' => 3]);
        $creator = User::query()->findOrFail(1);

        $this->actingAs($student);

        $periodOne = Period::query()->create([
            'name' => '2026 Ganjil',
            'default' => 1,
        ]);

        $periodTwo = Period::query()->create([
            'name' => '2026 Genap',
            'default' => 0,
        ]);

        $ownRegistrationOne = $this->createRegistration($student, $creator, $periodOne, 'Algoritma');
        $ownRegistrationTwo = $this->createRegistration($student, $creator, $periodTwo, 'Basis Data');
        $otherRegistration = $this->createRegistration($otherStudent, $creator, $periodOne, 'Jaringan');

        $visibleIds = StudentSubjectsWidget::getStudentSubjectsQuery()
            ->pluck('id')
            ->all();

        $this->assertContains($ownRegistrationOne->id, $visibleIds);
        $this->assertContains($ownRegistrationTwo->id, $visibleIds);
        $this->assertNotContains($otherRegistration->id, $visibleIds);
    }

    public function test_it_displays_the_logged_in_students_drive_folder_link(): void
    {
        $student = User::factory()->create(['role_id' => 3]);
        $creator = User::query()->findOrFail(1);
        $this->actingAs($student);

        $period = Period::query()->create([
            'name' => '2026 Genap',
            'default' => 1,
        ]);

        $registration = $this->createRegistration($student, $creator, $period, 'Pemrograman Web');
        $driveLocation = 'https://drive.google.com/drive/folders/student-folder';
        $registration->update(['drive_location' => $driveLocation]);

        Livewire::test(StudentSubjectsWidget::class)
            ->assertCanSeeTableRecords([$registration])
            ->assertTableColumnStateSet('drive_location', $driveLocation, $registration)
            ->assertSee('Open Folder')
            ->assertSee($driveLocation, escape: false);
    }

    public function test_it_displays_rps_links_for_the_students_own_enrolled_schedules(): void
    {
        $student = User::factory()->create(['role_id' => 3]);
        $other = User::factory()->create(['role_id' => 3]);
        $creator = User::query()->findOrFail(1);
        $activePeriod = Period::query()->create(['name' => 'Ganjil', 'default' => true]);
        $pastPeriod = Period::query()->create(['name' => 'Genap']);
        $active = $this->createRegistration($student, $creator, $activePeriod, 'PBO');
        $past = $this->createRegistration($student, $creator, $pastPeriod, 'PBO');
        $otherRegistration = $this->createRegistration($other, $creator, $activePeriod, 'Basis Data');

        $activeRps = 'https://drive.google.com/file/d/active-rps/view';
        $pastRps = 'https://drive.google.com/file/d/past-rps/view';
        $otherRps = 'https://drive.google.com/file/d/other-rps/view';

        $active->schedule->update(['rps_url' => $activeRps]);
        $past->schedule->update(['subject_id' => $active->schedule->subject_id, 'rps_url' => $pastRps]);
        $otherRegistration->schedule->update(['rps_url' => $otherRps]);

        $this->actingAs($student);

        Livewire::test(StudentSubjectsWidget::class)
            ->assertSee('href="'.$activeRps.'"', escape: false)
            ->assertSee('href="'.$pastRps.'"', escape: false)
            ->assertDontSee($otherRps, escape: false);
    }

    private function createRegistration(User $student, User $creator, Period $period, string $subjectName): Registration
    {
        $subject = Subject::query()->create([
            'user_id' => $creator->id,
            'code' => fake()->unique()->bothify('SUBJ##'),
            'name' => $subjectName,
        ]);

        $schedule = Schedule::query()->create([
            'user_id' => $creator->id,
            'period_id' => $period->id,
            'subject_id' => $subject->id,
            'note' => $subjectName,
        ]);

        return Registration::query()->create([
            'user_id' => $creator->id,
            'student_user_id' => $student->id,
            'schedule_id' => $schedule->id,
            'grade' => 'A',
        ]);
    }
}
