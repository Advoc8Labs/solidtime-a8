<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasUuids;
use Database\Factories\CalendarEventMappingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A8: the project and task a member last logged calendar events with this title and these attendees to.
 * Title and attendees are only stored as keyed hashes, see CalendarEventSignature.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $member_id
 * @property string $project_id
 * @property string|null $task_id
 * @property string $title_hash
 * @property list<string> $title_tokens
 * @property string $attendees_hash Empty when the event had no other attendees
 * @property int $use_count
 * @property Carbon $last_used_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Member $member
 * @property-read Project $project
 * @property-read Task|null $task
 *
 * @method static CalendarEventMappingFactory factory()
 */
class CalendarEventMapping extends Model
{
    /** @use HasFactory<CalendarEventMappingFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'title_tokens' => 'array',
        'use_count' => 'int',
        'last_used_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }
}
