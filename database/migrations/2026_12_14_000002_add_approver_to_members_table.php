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
            // A8: member who approves this member's time, a member of the same organization
            $table->uuid('approver_member_id')->nullable();
            $table->foreign('approver_member_id')
                ->references('id')
                ->on('members')
                ->nullOnDelete()
                ->cascadeOnUpdate();
            $table->index('approver_member_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('members', function (Blueprint $table): void {
            $table->dropForeign(['approver_member_id']);
            $table->dropIndex(['approver_member_id']);
            $table->dropColumn('approver_member_id');
        });
    }
};
