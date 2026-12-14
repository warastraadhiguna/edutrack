<?php

namespace Tests\Feature;

use App\Filament\Resources\Schedules\Pages\CreateSchedule;
use App\Filament\Resources\Schedules\Pages\EditSchedule;
use App\Filament\Resources\Schedules\Pages\ListSchedules;
use App\Models\Period;
use App\Models\Schedule;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ScheduleDriveLocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_drive_location_is_saved_from_the_schedule_form(): void
    {
        $superadmin = User::query()->findOrFail(1);
        $this->actingAs($superadmin);

        $period = Period::query()->create([
            'name' => 'Active Period',
            'default' => true,
        ]);

        $subject = Subject::query()->create([
            'user_id' => $superadmin->id,
            'code' => 'WEB',
            'name' => 'Web Programming',
        ]);

        $driveLocation = 'https://drive.google.com/drive/folders/example-folder-id';
        $rpsUrl = 'https://drive.google.com/file/d/rps-pbo/view';

        Livewire::test(CreateSchedule::class)
            ->fillForm([
                'subject_id' => $subject->id,
                'note' => 'Monday',
                'drive_location' => $driveLocation,
                'rps_url' => $rpsUrl,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $schedule = Schedule::query()->firstOrFail();

        $this->assertSame($period->id, $schedule->period_id);
        $this->assertSame($driveLocation, $schedule->drive_location);
        $this->assertSame($rpsUrl, $schedule->rps_url);

        Livewire::test(ListSchedules::class)
            ->assertSee('Open folder')
            ->assertSee($driveLocation, escape: false)
            ->assertSee('Buka RPS')
            ->assertSee('href="'.$rpsUrl.'"', escape: false);

        $updatedRpsUrl = 'https://docs.google.com/document/d/updated-rps/edit';

        Livewire::test(EditSchedule::class, ['record' => $schedule->getRouteKey()])
            ->fillForm(['rps_url' => $updatedRpsUrl])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($updatedRpsUrl, $schedule->refresh()->rps_url);
    }

    public function test_drive_location_must_be_a_valid_url(): void
    {
        $superadmin = User::query()->findOrFail(1);
        $this->actingAs($superadmin);

        Period::query()->create([
            'name' => 'Active Period',
            'default' => true,
        ]);

        $subject = Subject::query()->create([
            'user_id' => $superadmin->id,
            'code' => 'URL',
            'name' => 'URL Validation',
        ]);

        Livewire::test(CreateSchedule::class)
            ->fillForm([
                'subject_id' => $subject->id,
                'drive_location' => 'not-a-url',
                'rps_url' => 'https://drive.google.com.example.org/file/d/rps',
            ])
            ->call('create')
            ->assertHasFormErrors(['drive_location', 'rps_url']);

        $this->assertDatabaseCount('schedules', 0);
    }

    public function test_admin_can_open_schedule_rps_links_without_managing_schedules(): void
    {
        config(['app.env' => 'local']);

        $period = Period::query()->create(['name' => 'Active Period', 'default' => true]);
        $schedule = Schedule::query()->create([
            'period_id' => $period->id,
            'rps_url' => 'https://drive.google.com/file/d/course-rps/view',
        ]);
        $scheduleList = route('filament.admin.resources.schedules.index');
        $admin = User::factory()->create(['role_id' => 2]);

        $this->actingAs($admin)
            ->get($scheduleList)
            ->assertOk()
            ->assertSee('href="'.$schedule->rps_url.'"', escape: false);
        $this->get(route('filament.admin.resources.schedules.create'))->assertForbidden();
        $this->get(route('filament.admin.resources.schedules.edit', $schedule))->assertForbidden();
        $this->assertFalse($admin->can('delete', $schedule));
        $this->assertFalse($admin->can('deleteAny', Schedule::class));

        $this->actingAs(User::factory()->create(['role_id' => 3]))
            ->get($scheduleList)
            ->assertForbidden();
    }
}
