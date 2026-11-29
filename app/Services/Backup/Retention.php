<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\Log;

class Retention
{
    public function __construct(private Drive $drive) {}

    /** Caller holds Workspace's shared backup/cleanup lock. */
    public function clean(Workspace $workspace, bool $dryRun = true, ?bool $databaseOnly = null): array
    {
        $keep = filter_var(config('backups.keep'), FILTER_VALIDATE_INT);
        if ($keep === false || $keep < 1) {
            throw new Failure('BACKUP_KEEP must be a positive integer.');
        }
        $folder = (string) config('backups.folder_id');
        $this->drive->useWorkspace($workspace);
        $this->drive->assertFolder($folder);
        $groups = ['full' => [], 'database' => []];
        foreach ($this->drive->backupFiles($folder) as $file) {
            $kind = $this->kind($file['name'] ?? '');
            if ($kind !== null && $this->eligible($file, $folder)) {
                $groups[$kind][] = $file;
            }
        }
        $plan = [];
        foreach ($groups as $kind => $files) {
            if ($databaseOnly !== null && ($kind === 'database') !== $databaseOnly) {
                continue;
            }
            $latest = $workspace->read($kind === 'database' ? 'database-state' : 'state')['latest_zip'] ?? null;
            $latestId = ($latest['folder_id'] ?? null) === $folder ? ($latest['file_id'] ?? null) : null;
            // Filename date is the backup time; createdTime breaks same-minute ties.
            usort($files, fn ($a, $b) => strcmp($b['name'], $a['name'])
                ?: strcmp($b['createdTime'] ?? '', $a['createdTime'] ?? '')
                ?: (($b['id'] === $latestId) <=> ($a['id'] === $latestId)) ?: strcmp($b['id'], $a['id']));
            $survivors = array_slice($files, 0, $keep);
            $obsolete = array_slice($files, $keep);
            foreach ($obsolete as $file) {
                if (($latest['folder_id'] ?? null) === $folder && ($latest['file_id'] ?? null) === $file['id']) {
                    throw new Failure('Latest verified receipt would be deleted; check backup dates before cleanup.');
                }
            }
            // Recheck every keeper before any deletion, including both types in a manual run.
            if ($obsolete !== []) {
                foreach ($survivors as $file) {
                    $this->unchanged($file, $folder);
                }
            }
            $plan = array_merge($plan, $obsolete);
        }
        foreach ($plan as $file) {
            if (! $dryRun) {
                $this->unchanged($file, $folder);
                $this->drive->deleteBackup($file['id']);
                Log::info('Old backup permanently deleted.', ['archive' => $file['name'], 'drive_file_id' => $file['id']]);
            }
        }

        return $plan;
    }

    private function kind(string $name): ?string
    {
        if (! preg_match('/^(database-backup|backup)-(\d{4})-(\d{2})-(\d{2})-([01]\d|2[0-3])([0-5]\d)\.zip$/D', $name, $match)
            || ! checkdate((int) $match[3], (int) $match[4], (int) $match[2])) {
            return null;
        }

        return $match[1] === 'backup' ? 'full' : 'database';
    }

    private function eligible(array $file, string $folder): bool
    {
        return ! ($file['trashed'] ?? false) && ($file['mimeType'] ?? '') === 'application/zip'
            && in_array($folder, $file['parents'] ?? [], true) && (int) ($file['size'] ?? 0) > 0
            && preg_match('/^[a-f0-9]{32}$/iD', $file['md5Checksum'] ?? '');
    }

    private function unchanged(array $file, string $folder): void
    {
        $current = $this->drive->metadata($file['id']) ?? [];
        if (! $this->eligible($current, $folder) || ($current['name'] ?? '') !== $file['name']) {
            throw new Failure('A backup changed or is unavailable; cleanup stopped.');
        }
        $this->drive->assertMetadata(['file_id' => $file['id'], 'folder_id' => $folder,
            'bytes' => (int) $file['size'], 'md5' => $file['md5Checksum']], $current);
    }
}
