<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mdb_workflow_transformer_approvals', function (Blueprint $table) {
            $table->foreignId('revision_id')->nullable()->constrained('mdb_workflow_revisions')->restrictOnDelete();
        });
        // Bind approvals already recorded by the individual-verification workflow.
        foreach (DB::table('mdb_workflow_decisions')->where('decision', 'approve')->orderByDesc('id')->cursor() as $decision) {
            $validation = json_decode($decision->validation ?? '{}', true);
            if (! empty($validation['transformer_id'])) {
                DB::table('mdb_workflow_transformer_approvals')->where('batch_id', $decision->batch_id)
                    ->where('transformer_id', $validation['transformer_id'])->where('approved_by', $decision->decided_by)
                    ->whereNull('revision_id')->update(['revision_id' => $decision->revision_id]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('mdb_workflow_transformer_approvals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('revision_id');
        });
    }
};
