<?php

namespace App\Console\Commands;

use App\Services\Backup\Failure;
use App\Services\Backup\Retention;
use App\Services\Backup\Workspace;
use Illuminate\Console\Command;

class CleanBackups extends Command
{
    protected $signature = 'backup:clean {--dry-run : Preview only (the default)} {--force : Permanently delete older backup ZIPs}';

    protected $description = 'Keep the latest configured number of full and database backups separately in the dedicated Drive folder';

    public function handle(Retention $retention): int
    {
        $lock = null;
        try {
            $workspace = new Workspace;
            $lock = $workspace->lock();
            if (! $lock) {
                $this->error('Another backup or cleanup is running. Retry after it finishes.');

                return self::FAILURE;
            }
            $dryRun = ! $this->option('force') || $this->option('dry-run');
            $plan = $retention->clean($workspace, $dryRun);
            foreach ($plan as $file) {
                $this->line(($dryRun ? 'Would permanently delete: ' : 'Deleted: ').$file['name'].' ['.$file['id'].']');
            }
            $this->info(count($plan).' older backup(s) '.($dryRun ? 'selected; no files deleted.' : 'deleted.'));
            $this->info('Keeping up to '.config('backups.keep').' of each type. Other files and local failed runs are left untouched.');

            return self::SUCCESS;
        } catch (\Throwable $error) {
            $this->error('Backup cleanup failed; it may be partially complete. Check the Drive connection, folder, BACKUP_KEEP and docs/BACKUPS.md.');
            if ($error instanceof Failure) {
                $this->error($error->getMessage());
            }

            return self::FAILURE;
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }
}
