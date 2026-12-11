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
        Schema::table('projects', function (Blueprint $table): void {
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            // none, estimate or approved (PlanStatus)
            $table->string('plan_status')->default('none');
            $table->dateTime('approved_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn(['starts_on', 'ends_on', 'plan_status', 'approved_at']);
        });
    }
};
