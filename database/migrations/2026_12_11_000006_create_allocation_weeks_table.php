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
        Schema::create('allocation_weeks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('allocation_id');
            $table->foreign('allocation_id')
                ->references('id')
                ->on('project_allocations')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            // Monday of the ISO week
            $table->date('week_start');
            // Planned seconds in that week, weeks without planned time have no row
            $table->unsignedInteger('seconds');
            $table->timestamps();
            $table->unique(['allocation_id', 'week_start']);
            $table->index('week_start');
        });

        DB::statement('ALTER TABLE allocation_weeks ADD CONSTRAINT allocation_weeks_week_start_is_monday_check CHECK (EXTRACT(ISODOW FROM week_start) = 1)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('allocation_weeks');
    }
};
