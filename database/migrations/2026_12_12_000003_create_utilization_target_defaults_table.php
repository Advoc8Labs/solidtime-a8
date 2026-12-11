<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('utilization_target_defaults', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
            // job_title, department or employment_type (UtilizationTargetKind)
            $table->string('kind');
            // Job title, department name or employment type value, matched case-insensitively
            $table->string('value');
            // Billable utilization target in percent of available capacity
            $table->unsignedSmallInteger('target');
            $table->timestamps();
        });
        DB::statement('CREATE UNIQUE INDEX utilization_target_defaults_unique ON utilization_target_defaults (organization_id, kind, LOWER(value))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('utilization_target_defaults');
    }
};
