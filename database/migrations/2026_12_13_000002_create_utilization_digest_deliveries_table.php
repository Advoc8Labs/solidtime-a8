<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A8: one row per organization and week in which the weekly utilization email was sent. The unique key makes the
 * digest command idempotent: a repeated or concurrent run can't claim the same week twice.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('utilization_digest_deliveries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            // Monday of the week the digest was sent in, in the organization timezone
            $table->date('period_start');
            $table->timestampTz('sent_at');
            // Emails queued, 0 when there was nothing to report
            $table->unsignedInteger('recipient_count')->default(0);
            $table->unique(['organization_id', 'period_start']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('utilization_digest_deliveries');
    }
};
