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
        Schema::table('organizations', function (Blueprint $table): void {
            // A8: plan vs actual, a project is flagged when its variance is more than this many percent over or under the plan
            $table->unsignedSmallInteger('plan_variance_threshold')->default(10);
            // A8: utilization colors, amber when the utilization is at most this many points under the target, red below that
            $table->unsignedSmallInteger('utilization_amber_points')->default(10);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->dropColumn(['plan_variance_threshold', 'utilization_amber_points']);
        });
    }
};
