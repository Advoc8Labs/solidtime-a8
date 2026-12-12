<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A8 time suggestions: project + task combinations a member pinned in the suggestions panel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('time_suggestion_pins', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
            $table->uuid('member_id');
            $table->foreign('member_id')
                ->references('id')
                ->on('members')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->uuid('project_id');
            $table->foreign('project_id')
                ->references('id')
                ->on('projects')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            // Null pins the project without a task
            $table->uuid('task_id')->nullable();
            $table->foreign('task_id')
                ->references('id')
                ->on('tasks')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->timestamps();
            $table->index('project_id');
            $table->index('task_id');
        });

        // A combination is pinned at most once per member
        DB::statement('CREATE UNIQUE INDEX time_suggestion_pins_member_project_task_unique ON time_suggestion_pins (member_id, project_id, task_id) WHERE task_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX time_suggestion_pins_member_project_unique ON time_suggestion_pins (member_id, project_id) WHERE task_id IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('time_suggestion_pins');
    }
};
