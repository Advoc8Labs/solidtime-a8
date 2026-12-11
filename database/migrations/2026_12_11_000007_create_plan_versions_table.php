<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('plan_versions', function (Blueprint $table): void {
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
            // 0 is the approved baseline, 1, 2, ... are changes
            $table->unsignedInteger('number');
            // baseline or change (PlanVersionKind)
            $table->string('kind');
            $table->text('reason')->nullable();
            // not_needed, pending or approved (ClientSignoff)
            $table->string('client_signoff')->default('not_needed');
            // All allocations of the project with their weeks at the time the version was saved
            $table->jsonb('snapshot');
            $table->unsignedBigInteger('total_seconds');
            // Cents, null when no rate was known
            $table->bigInteger('total_billable')->nullable();
            $table->bigInteger('total_cost')->nullable();
            $table->uuid('created_by_member_id')->nullable();
            $table->foreign('created_by_member_id')
                ->references('id')
                ->on('members')
                ->nullOnDelete()
                ->cascadeOnUpdate();
            $table->timestamps();
            $table->unique(['project_id', 'number']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('plan_versions');
    }
};
