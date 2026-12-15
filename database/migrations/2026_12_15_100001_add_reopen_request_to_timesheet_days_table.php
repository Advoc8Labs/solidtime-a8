<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A8: an approved day remembers that its member asked to reopen it, and why, until an approver acts on it.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('timesheet_days', function (Blueprint $table): void {
            $table->timestamp('reopen_requested_at')->nullable();
            $table->text('reopen_request_message')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('timesheet_days', function (Blueprint $table): void {
            $table->dropColumn(['reopen_requested_at', 'reopen_request_message']);
        });
    }
};
