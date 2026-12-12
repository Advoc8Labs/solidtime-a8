<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A8 time suggestions: which project and task a member logged a calendar event to, so the next similar event can be
 * preselected. Titles and attendees are only stored as keyed hashes (see CalendarEventSignature), never as text.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_event_mappings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
            $table->uuid('member_id');
            $table->foreign('member_id')
                ->references('id')
                ->on('members')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->uuid('project_id');
            $table->foreign('project_id')
                ->references('id')
                ->on('projects')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->uuid('task_id')->nullable();
            $table->foreign('task_id')
                ->references('id')
                ->on('tasks')
                ->nullOnDelete()
                ->cascadeOnUpdate();
            // Hash of the sorted title words, identifies the title
            $table->string('title_hash', 64);
            // Hashes of the title words, to compare titles
            $table->jsonb('title_tokens');
            // Hash of the sorted attendee emails (without the member), empty when there are none
            $table->string('attendees_hash', 64)->default('');
            $table->unsignedInteger('use_count')->default(1);
            $table->timestampTz('last_used_at');
            $table->timestamps();
            $table->unique(['member_id', 'title_hash', 'attendees_hash']);
            $table->index(['member_id', 'attendees_hash']);
            $table->index(['member_id', 'last_used_at']);
            $table->index('project_id');
            $table->index('task_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_event_mappings');
    }
};
