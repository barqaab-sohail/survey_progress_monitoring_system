<?php

namespace App\Models\Mdb;

use Illuminate\Database\Eloquent\Model;

class TransformerApproval extends Model
{
    protected $table = 'mdb_workflow_transformer_approvals';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['revision_id' => 'integer', 'approved_at' => 'datetime'];
    }
}
