<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TimesheetDayStatus;
use App\Models\Concerns\CustomAuditable;
use App\Models\Concerns\HasUuids;
use Database\Factories\TimesheetDayFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * One day of a member's timesheet that was submitted for approval. Days without a row are drafts.
 * The day is a calendar date in the member's timezone.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $member_id
 * @property Carbon $date
 * @property TimesheetDayStatus $status
 * @property int $tracked_seconds Tracked time of the day when it was last submitted
 * @property Carbon $submitted_at
 * @property Carbon|null $reviewed_at
 * @property string|null $reviewed_by_member_id
 * @property string|null $comment Comment of the approver when the day was returned
 * @property Carbon|null $reopen_requested_at A8: when the member asked to reopen the approved day, until an approver acts on it
 * @property string|null $reopen_request_message A8: the member's message with the reopen request
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Organization $organization
 * @property-read Member $member
 * @property-read Member|null $reviewedBy
 *
 * @method static TimesheetDayFactory factory()
 */
class TimesheetDay extends Model implements AuditableContract
{
    use CustomAuditable;

    /** @use HasFactory<TimesheetDayFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'date' => 'date',
        'status' => TimesheetDayStatus::class,
        'tracked_seconds' => 'integer',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'reopen_requested_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'reviewed_by_member_id');
    }
}
