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
        // A8 time suggestions: a pin can also name a task. Pins without a task are the project pins of the project
        // picker, pins with a task only show in the suggestions panel. One pin per member, project and task.
        Schema::table('pinned_projects', function (Blueprint $table): void {
            $table->uuid('task_id')->nullable()->after('project_id');
            $table->foreign('task_id')
                ->references('id')
                ->on('tasks')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->dropUnique(['member_id', 'project_id']);
        });
        DB::statement('CREATE UNIQUE INDEX pinned_projects_member_project_task_unique ON pinned_projects (member_id, project_id, task_id) WHERE task_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX pinned_projects_member_project_unique ON pinned_projects (member_id, project_id) WHERE task_id IS NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Task pins have no place in the old table
        DB::table('pinned_projects')->whereNotNull('task_id')->delete();
        DB::statement('DROP INDEX pinned_projects_member_project_task_unique');
        DB::statement('DROP INDEX pinned_projects_member_project_unique');
        Schema::table('pinned_projects', function (Blueprint $table): void {
            $table->dropForeign(['task_id']);
            $table->dropColumn('task_id');
            $table->unique(['member_id', 'project_id']);
        });
    }
};
