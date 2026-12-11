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
            // fte, freelance or crew (EmploymentType)
            $table->string('employment_type')->default('fte');
            $table->string('job_title')->nullable();
            $table->string('department')->nullable();
            // Seconds per week, null means the default of 40 hours
            $table->unsignedInteger('weekly_capacity')->nullable();
            // Array of Weekday values, null means monday to friday
            $table->jsonb('working_days')->nullable();
            // Cents per hour, only visible with the resourcing:view-costs permission
            $table->unsignedInteger('cost_rate')->nullable();
            $table->date('available_from')->nullable();
            $table->date('available_until')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('members', function (Blueprint $table): void {
            $table->dropColumn([
                'employment_type',
                'job_title',
                'department',
                'weekly_capacity',
                'working_days',
                'cost_rate',
                'available_from',
                'available_until',
            ]);
        });
    }
};
