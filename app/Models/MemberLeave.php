<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\LeaveKind;
use App\Models\Concerns\CustomAuditable;
use App\Models\Concerns\HasUuids;
use Database\Factories\MemberLeaveFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Days a member is not available, both days are included.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $member_id
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property LeaveKind $kind
 * @property string|null $note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Organization $organization
 * @property-read Member $member
 *
 * @method static MemberLeaveFactory factory()
 */
class MemberLeave extends Model implements AuditableContract
{
    use CustomAuditable;

    /** @use HasFactory<MemberLeaveFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'starts_on' => 'date',
        'ends_on' => 'date',
        'kind' => LeaveKind::class,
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
     * Leaves that cover at least one day between the two dates (both included).
     *
     * @param  Builder<MemberLeave>  $builder
     * @return Builder<MemberLeave>
     */
    public function scopeOverlapping(Builder $builder, Carbon $from, Carbon $to): Builder
    {
        return $builder->where('starts_on', '<=', $to->toDateString())
            ->where('ends_on', '>=', $from->toDateString());
    }
}
