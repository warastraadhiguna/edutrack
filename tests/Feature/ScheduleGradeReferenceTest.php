<?php

namespace Tests\Feature;

use App\Filament\Resources\Registrations\Pages\ListRegistrations;
use App\Filament\Resources\Schedules\Pages\CreateSchedule;
use App\Filament\Resources\Schedules\Pages\EditSchedule;
use App\Models\Period;
use App\Models\Registration;
use App\Models\Schedule;
use App\Models\Subject;
use App\Models\Task;
use App\Models\TaskDetail;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ScheduleGradeReferenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_bulk_grading_applies_filters_and_search_across_pages_with_each_schedules_reference(): void
    {
        $superadmin = User::query()->findOrFail(1);
        $this->actingAs($superadmin);
        $period = Period::query()->create(['name' => 'Aktif', 'default' => true]);
        $subject = Subject::query()->create(['code' => 'TC613B', 'name' => 'Pemrograman']);
        $otherSubject = Subject::query()->create(['code' => 'TC614', 'name' => 'Mata kuliah lain']);
        $default = Schedule::query()->create(['period_id' => $period->id, 'subject_id' => $subject->id]);
        $custom = Schedule::query()->create([
            'period_id' => $period->id,
            'subject_id' => $subject->id,
            'grade_reference' => [
                ['grade' => 'A-', 'minimum' => 80],
                ['grade' => 'E', 'minimum' => 0],
            ],
        ]);
        $outside = Schedule::query()->create(['period_id' => $period->id, 'subject_id' => $otherSubject->id]);
        $tasks = collect([$default, $custom, $outside])->mapWithKeys(fn (Schedule $schedule): array => [
            $schedule->id => Task::query()->create(['schedule_id' => $schedule->id, 'name' => 'Tugas dinilai']),
        ]);

        $register = function (Schedule $schedule, string $name, ?float $score, ?string $grade = null) use ($tasks): Registration {
            $student = User::factory()->create(['name' => $name, 'role_id' => 3]);
            if ($score !== null) {
                TaskDetail::query()->create([
                    'task_id' => $tasks[$schedule->id]->id,
                    'user_id' => $student->id,
                    'document_link' => '',
                    'score' => $score,
                ]);
            }

            return Registration::query()->create(['schedule_id' => $schedule->id, 'student_user_id' => $student->id, 'grade' => $grade]);
        };
        $matching = [
            [$register($default, 'Kelompok 1', 83), 'AB'],
            [$register($default, 'Kelompok 2', 83, 'E'), 'AB'],
            [$register($custom, 'Kelompok 3', 83), 'A-'],
            [$register($custom, 'Kelompok 4', 83, 'A-'), 'A-'],
            [$register($custom, 'Kelompok 5', 83), 'A-'],
            [$register($custom, 'Kelompok 6', 83), 'A-'],
            [$register($custom, 'Kelompok 7', null, 'D'), 'D'],
        ];
        $differentSearch = $register($default, 'Cadangan', 83, 'E');
        $differentSubject = $register($outside, 'Kelompok lain', 83, 'E');

        $page = Livewire::test(ListRegistrations::class)
            ->set('tableRecordsPerPage', 5)
            ->filterTable('subject_id', $subject->id)
            ->searchTable('Kelompok')
            ->mountAction(TestAction::make('applyGradeReferenceToFiltered')->table());

        $this->assertCount(5, $page->instance()->getTableRecords());
        $description = (string) $page->instance()->getMountedAction()->getModalDescription();
        $this->assertStringContainsString('5 grade akan disimpan, termasuk 1 grade lama', $description);
        $this->assertStringContainsString('1 sudah sesuai dan 1 tanpa nilai angka', $description);

        $page->callMountedAction()->assertHasNoActionErrors();
        foreach ($matching as [$registration, $expected]) {
            $this->assertSame($expected, $registration->refresh()->grade);
        }
        $this->assertSame('E', $differentSearch->refresh()->grade);
        $this->assertSame('E', $differentSubject->refresh()->grade);

        $this->actingAs(User::factory()->create(['role_id' => 2]));
        Livewire::test(ListRegistrations::class)->assertActionHidden(TestAction::make('applyGradeReferenceToFiltered')->table());
    }

    public function test_registration_uses_its_own_saved_schedule_reference_and_can_return_to_default(): void
    {
        $this->actingAs(User::query()->findOrFail(1));
        $period = Period::query()->create(['name' => 'Aktif', 'default' => true]);
        $subject = Subject::query()->create(['code' => 'TC613B', 'name' => 'Pemrograman']);

        Livewire::test(CreateSchedule::class)
            ->fillForm([
                'subject_id' => $subject->id,
                'grade_reference' => [
                    ['grade' => 'e', 'minimum' => '0'],
                    ['grade' => 'a-', 'minimum' => '82,5'],
                    ['grade' => 'A', 'minimum' => '90'],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $custom = Schedule::query()->firstOrFail();
        $default = Schedule::query()->create(['period_id' => $period->id, 'subject_id' => $subject->id]);
        $this->assertEquals([
            ['grade' => 'A', 'minimum' => 90],
            ['grade' => 'A-', 'minimum' => 82.5],
            ['grade' => 'E', 'minimum' => 0],
        ], $custom->grade_reference);

        $student = User::factory()->create(['role_id' => 3]);
        $customRegistration = Registration::query()->create(['schedule_id' => $custom->id, 'student_user_id' => $student->id]);
        $defaultRegistration = Registration::query()->create(['schedule_id' => $default->id, 'student_user_id' => $student->id]);

        $list = Livewire::test(ListRegistrations::class);
        foreach ([$customRegistration, $defaultRegistration] as $registration) {
            $list->callAction(TestAction::make('applyGradeReference')->table($registration), data: ['numeric_score' => '85,0'])
                ->assertHasNoActionErrors();
        }
        $this->assertSame('A-', $customRegistration->refresh()->grade);
        $this->assertSame('A', $defaultRegistration->refresh()->grade);

        Livewire::test(EditSchedule::class, ['record' => $custom->getRouteKey()])
            ->fillForm(['grade_reference' => []])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertEmpty($custom->refresh()->grade_reference);
        $this->assertSame('A-', $customRegistration->refresh()->grade);

        Livewire::test(ListRegistrations::class)
            ->callAction(TestAction::make('applyGradeReference')->table($customRegistration), data: ['numeric_score' => '85,0'])
            ->assertHasNoActionErrors();
        $this->assertSame('A', $customRegistration->refresh()->grade);
    }

    public function test_grade_reference_must_have_unique_boundaries_and_cover_zero(): void
    {
        $this->actingAs(User::query()->findOrFail(1));
        Period::query()->create(['name' => 'Aktif', 'default' => true]);
        $subject = Subject::query()->create(['code' => 'TEST', 'name' => 'Pengujian']);

        $form = Livewire::test(CreateSchedule::class);
        foreach ([
            [['grade' => 'A', 'minimum' => '85'], ['grade' => 'B', 'minimum' => '85,0'], ['grade' => 'E', 'minimum' => 0]],
            [['grade' => 'A', 'minimum' => '85'], ['grade' => 'a', 'minimum' => '80'], ['grade' => 'E', 'minimum' => 0]],
            [['grade' => 'A', 'minimum' => '85'], ['grade' => 'E', 'minimum' => '10']],
        ] as $reference) {
            $form->fillForm(['subject_id' => $subject->id, 'grade_reference' => $reference])
                ->call('create')
                ->assertHasFormErrors(['grade_reference']);
        }

        $this->assertDatabaseEmpty('schedules');
    }
}
