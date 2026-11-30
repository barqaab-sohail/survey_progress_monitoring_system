<?php

namespace App\Models\Mdb;

use Illuminate\Database\Eloquent\Model;

class MissingTransformer extends Model
{
    protected $table = 'mdb_workflow_missing_transformers';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['completed_at' => 'datetime'];
    }

    public function batch()
    {
        return $this->belongsTo(SurveyBatch::class, 'batch_id');
    }
}
