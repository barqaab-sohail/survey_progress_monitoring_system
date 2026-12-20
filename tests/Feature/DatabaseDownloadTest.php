<?php

namespace Tests\Feature;

use App\Enums\RecordStatus;
use App\Enums\UserRole;
use App\Models\User;
use App\Services\Backup\DatabaseExporter;
use App\Services\Backup\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseDownloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_and_other_roles_cannot_download(): void
    {
        $this->post(route('admin.database-backup.download'))->assertRedirect();
        $this->actingAs(User::factory()->create(['role' => UserRole::ProjectManager, 'status' => RecordStatus::Active]));
        $this->post(route('admin.database-backup.download'))->assertForbidden();
    }

    public function test_super_admin_downloads_fresh_sql_and_temporary_files_are_cleaned(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::SuperAdmin, 'status' => RecordStatus::Active]));
        $this->get(route('admin.database-backup.index'))->assertOk()->assertSee('Download database (.sql)');
        $directory = sys_get_temp_dir().'/sql-download-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $lock = fopen('php://temp', 'w+');
        $workspace = $this->mock(Workspace::class);
        $workspace->shouldReceive('lock')->once()->andReturn($lock);
        $workspace->shouldReceive('createRun')->once()->andReturn($directory);
        $workspace->shouldReceive('cleanRun')->once()->with($directory)->andReturnUsing(function () use ($directory) {
            unlink($directory.'/database.sql');
            rmdir($directory);
        });
        $sql = "CREATE TABLE example (id INT);\nINSERT INTO example VALUES (42);\n";
        $this->mock(DatabaseExporter::class)->shouldReceive('export')->once()->with($directory, $workspace)
            ->andReturnUsing(function () use ($directory, $sql) {
                file_put_contents($directory.'/database.sql', $sql);

                return [];
            });
        $response = $this->post(route('admin.database-backup.download'))->assertOk();
        $response->assertHeader('Content-Type', 'application/sql');
        $this->assertStringContainsString('.sql', $response->headers->get('Content-Disposition'));
        $this->assertSame($sql, $response->streamedContent());
        $this->assertDirectoryDoesNotExist($directory);
        $this->assertFalse(is_resource($lock));
    }

    public function test_busy_backup_returns_an_error_without_exporting(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::SuperAdmin, 'status' => RecordStatus::Active]));
        $this->mock(Workspace::class)->shouldReceive('lock')->once()->andReturn(false);
        $this->mock(DatabaseExporter::class)->shouldNotReceive('export');
        $this->from(route('admin.database-backup.index'))->post(route('admin.database-backup.download'))
            ->assertRedirect(route('admin.database-backup.index'))->assertSessionHasErrors('backup');
    }
}
