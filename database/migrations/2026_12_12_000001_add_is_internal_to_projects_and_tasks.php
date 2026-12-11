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
        // Internal work (pitches, admin, training): shown in utilization, but not counted as client work
        Schema::table('projects', function (Blueprint $table): void {
            $table->boolean('is_internal')->default(false);
        });
        Schema::table('tasks', function (Blueprint $table): void {
            $table->boolean('is_internal')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn('is_internal');
        });
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropColumn('is_internal');
        });
    }
};
