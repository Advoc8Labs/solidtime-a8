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
        Schema::table('members', function (Blueprint $table): void {
            $table->uuid('timesheet_approver_member_id')->nullable();
            $table->foreign('timesheet_approver_member_id')
                ->references('id')
                ->on('members')
                ->nullOnDelete()
                ->cascadeOnUpdate();
        });

        Schema::create('timesheet_days', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->uuid('member_id');
            $table->foreign('member_id')
                ->references('id')
                ->on('members')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->date('date');
            $table->string('status');
            $table->integer('tracked_seconds')->default(0);
            $table->timestamp('submitted_at');
            $table->timestamp('reviewed_at')->nullable();
            $table->uuid('reviewed_by_member_id')->nullable();
            $table->foreign('reviewed_by_member_id')
                ->references('id')
                ->on('members')
                ->nullOnDelete()
                ->cascadeOnUpdate();
            $table->text('comment')->nullable();
            $table->timestamps();

            $table->unique(['member_id', 'date']);
            $table->index(['organization_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('timesheet_days');
        Schema::table('members', function (Blueprint $table): void {
            $table->dropForeign(['timesheet_approver_member_id']);
            $table->dropColumn('timesheet_approver_member_id');
        });
    }
};
