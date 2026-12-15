<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mdb_workflow_transformer_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('mdb_workflow_batches')->cascadeOnDelete();
            $table->foreignId('transformer_id')->unique()->constrained('mdb_workflow_transformers')->cascadeOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->char('content_sha256', 64);
            $table->dateTime('approved_at');
            $table->text('comments')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mdb_workflow_transformer_approvals');
    }
};
