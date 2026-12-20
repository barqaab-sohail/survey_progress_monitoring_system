<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Backup\DatabaseExporter;
use App\Services\Backup\Failure;
use App\Services\Backup\Workspace;

class DatabaseBackupController extends Controller
{
    public function index()
    {
        return view('admin.database-backup');
    }

    public function download(DatabaseExporter $exporter)
    {
        $workspace = null;
        $directory = null;
        $lock = null;

        try {
            $workspace = app(Workspace::class);
            $lock = $workspace->lock();
            if (! $lock) {
                throw new Failure('A database backup is already running. Please try again shortly.');
            }
            $directory = $workspace->createRun();
            $exporter->export($directory, $workspace);
        } catch (\Throwable $error) {
            try {
                if ($directory) {
                    $workspace->cleanRun($directory);
                }
            } finally {
                if (is_resource($lock)) {
                    fclose($lock);
                }
            }

            return back()->withErrors(['backup' => $error instanceof Failure
                ? $error->getMessage()
                : 'The database backup could not be generated. Please check the server backup configuration.']);
        }

        return response()->streamDownload(function () use ($workspace, $directory, $lock) {
            try {
                $file = fopen($directory.'/database.sql', 'rb');
                try {
                    fpassthru($file);
                } finally {
                    fclose($file);
                }
            } finally {
                try {
                    $workspace->cleanRun($directory);
                } finally {
                    fclose($lock);
                }
            }
        }, 'database-'.now()->format('Y-m-d_H-i-s').'.sql', [
            'Content-Type' => 'application/sql',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
