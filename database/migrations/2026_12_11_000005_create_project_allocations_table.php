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
        Schema::create('project_allocations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
            $table->uuid('project_id');
            $table->foreign('project_id')
                ->references('id')
                ->on('projects')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            // Null means a role-only line ("Designer") that is not assigned to a person yet
            $table->uuid('member_id')->nullable();
            $table->foreign('member_id')
                ->references('id')
                ->on('members')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
            $table->string('role_label')->nullable();
            $table->boolean('is_tentative')->default(false);
            $table->text('note')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['organization_id', 'member_id']);
            $table->index(['project_id', 'sort_order']);
        });

        // One line per person per project
        DB::statement('CREATE UNIQUE INDEX project_allocations_project_id_member_id_unique ON project_allocations (project_id, member_id) WHERE member_id IS NOT NULL');
        // A line is either for a person or for a role
        DB::statement('ALTER TABLE project_allocations ADD CONSTRAINT project_allocations_member_or_role_check CHECK (member_id IS NOT NULL OR role_label IS NOT NULL)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('project_allocations');
    }
};
