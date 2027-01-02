<?php

namespace App\Models\Mdb;

use App\Casts\MdbUtcDateTime;
use App\Models\Project;
use Illuminate\Database\Eloquent\Model;

class Configuration extends Model
{
    protected $table = 'mdb_workflow_configurations';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['epsg' => 'integer', 'settings' => 'array', 'load_assumptions' => 'array', 'revision' => 'integer', 'approved_at' => MdbUtcDateTime::class];
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    protected static function booted(): void
    {
        static::saved(function (self $configuration) {
            if ($configuration->wasRecentlyCreated || $configuration->wasChanged(['epsg', 'settings', 'load_assumptions', 'approved_by', 'approved_at'])) {
                self::supersedeExports($configuration->project_id);
            }
        });
    }

    public static function supersedeExports(?int $projectId = null): void
    {
        $batches = SurveyBatch::query()->when($projectId !== null, fn ($query) => $query->where('project_id', $projectId));
        ExportJob::whereIn('batch_id', $batches->select('id'))->whereNull('superseded_at')
            ->update(['superseded_at' => now('UTC')]);
    }
}
