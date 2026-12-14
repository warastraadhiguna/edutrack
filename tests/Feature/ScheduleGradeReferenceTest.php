<?php

namespace Tests\Feature;

use App\Filament\Resources\Registrations\Pages\ListRegistrations;
use App\Filament\Resources\Schedules\Pages\CreateSchedule;
use App\Filament\Resources\Schedules\Pages\EditSchedule;
use App\Models\Period;
use App\Models\Registration;
use App\Models\Schedule;
use App\Models\Subject;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ScheduleGradeReferenceTest extends TestCase
{
    use RefreshDatabase;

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
