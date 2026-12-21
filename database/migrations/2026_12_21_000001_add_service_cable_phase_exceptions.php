<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mdb_workflow_service_cables', function (Blueprint $table) {
            $table->boolean('phase_exception')->default(false);
            $table->text('phase_exception_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mdb_workflow_service_cables', function (Blueprint $table) {
            $table->dropColumn(['phase_exception', 'phase_exception_reason']);
        });
    }
};
