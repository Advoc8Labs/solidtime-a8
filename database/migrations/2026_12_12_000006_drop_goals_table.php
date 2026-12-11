<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * The goals feature was removed from this fork, its table and data go with it.
     */
    public function up(): void
    {
        Schema::dropIfExists('goals');
    }

    /**
     * Reverse the migrations.
     * Recreates the table as it was, without the rows it held.
     */
    public function down(): void
    {
        Schema::create('goals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('type');
            $table->string('comparison');
            $table->unsignedBigInteger('target_seconds');
            $table->string('period');
            $table->jsonb('filters');
            $table->string('timezone');
            $table->string('week_start');
            $table->dateTime('archived_at')->nullable();
            $table->uuid('organization_id');
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
            $table->uuid('member_id')->nullable();
            $table->foreign('member_id')
                ->references('id')
                ->on('members')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
            $table->timestamps();
            $table->index(['organization_id', 'member_id']);
            $table->index(['organization_id', 'type']);
        });
    }
};
