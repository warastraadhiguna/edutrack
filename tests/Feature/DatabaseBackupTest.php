<?php

namespace Tests\Feature;

use App\Models\Period;
use App\Models\User;
use PDO;
use Tests\TestCase;

class DatabaseBackupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // SQLite requires a connection outside a test transaction for VACUUM INTO.
        config([
            'database.default' => 'backup_test',
            'database.connections.backup_test' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);

        $this->artisan('migrate')->assertSuccessful();
    }

    public function test_only_superadmin_can_see_the_backup_button_or_request_a_backup(): void
    {
        config(['app.env' => 'local']);

        $downloadUrl = route('admin.database-backup.download');
        $dashboardUrl = route('filament.admin.pages.dashboard');

        $this->post($downloadUrl)->assertForbidden();

        foreach ([2, 3] as $roleId) {
            $this->actingAs(User::factory()->create(['role_id' => $roleId]));

            $this->get($dashboardUrl)->assertOk()->assertDontSee('Unduh Backup Database');
            $this->post($downloadUrl)->assertForbidden();
        }

        $this->actingAs(User::factory()->create(['role_id' => 1]))
            ->get($dashboardUrl)
            ->assertOk()
            ->assertSee('Unduh Backup Database');
    }

    public function test_superadmin_can_download_a_readable_sqlite_backup(): void
    {
        $student = User::factory()->create(['role_id' => 3]);
        Period::query()->create(['name' => 'Archived semester']);
        $this->freezeTime();

        $response = $this->actingAs(User::factory()->create(['role_id' => 1]))
            ->post(route('admin.database-backup.download'))
            ->assertOk()
            ->assertDownload('edutrack-backup-'.now()->format('Y-m-d_His').'.sqlite');

        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $path = $response->baseResponse->getFile()->getPathname();

        try {
            $snapshot = new PDO('sqlite:'.$path);
            $studentQuery = $snapshot->prepare('select email from users where id = ?');
            $studentQuery->execute([$student->id]);

            $this->assertSame('ok', $snapshot->query('pragma integrity_check')->fetchColumn());
            $this->assertSame($student->email, $studentQuery->fetchColumn());
            $this->assertSame('Archived semester', $snapshot->query('select name from periods')->fetchColumn());
        } finally {
            unset($studentQuery, $snapshot);
            ob_start();

            try {
                $response->baseResponse->sendContent();
            } finally {
                ob_end_clean();
            }
        }

        $this->assertFileDoesNotExist($path);
    }
}
