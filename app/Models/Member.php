<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ContractCapPeriod;
use App\Enums\EmploymentType;
use App\Enums\Weekday;
use App\Models\Concerns\CustomAuditable;
use App\Models\Concerns\HasUuids;
use Database\Factories\MemberFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * @property string $id
 * @property string $role
 * @property int|null $billable_rate
 * @property string $organization_id
 * @property string $user_id
 * @property EmploymentType $employment_type
 * @property string|null $job_title
 * @property string|null $department
 * @property int|null $weekly_capacity Seconds per week, null means the default (see effectiveWeeklyCapacity)
 * @property array<int, string>|null $working_days Weekday values, null means monday to friday
 * @property int|null $cost_rate Cents per hour
 * @property Carbon|null $available_from
 * @property Carbon|null $available_until
 * @property string|null $timesheet_approver_member_id Member who approves this member's timesheet
 * @property int|null $utilization_target Billable utilization target in percent, null: organization defaults
 * @property int|null $contract_cap_seconds Maximum seconds per contract cap period
 * @property ContractCapPeriod|null $contract_cap_period
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Organization $organization
 * @property-read User $user
 * @property-read Collection<int, ProjectMember> $projectMembers
 * @property-read Collection<int, TimeEntry> $timeEntries
 * @property-read Collection<int, Goal> $goals
 * @property-read Collection<int, MemberLeave> $leaves
 * @property-read Collection<int, ProjectAllocation> $allocations
 * @property-read Member|null $timesheetApprover
 *
 * @method static MemberFactory factory()
 */
class Member extends Pivot implements AuditableContract
{
    use CustomAuditable;

    /** @use HasFactory<MemberFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * The table associated with the pivot model.
     *
     * @var string
     */
    protected $table = 'members';

    public const int DEFAULT_WEEKLY_CAPACITY = 40 * 3600;

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'employment_type' => EmploymentType::class,
        'weekly_capacity' => 'int',
        'working_days' => 'array',
        'cost_rate' => 'int',
        'available_from' => 'date',
        'available_until' => 'date',
        'utilization_target' => 'int',
        'contract_cap_seconds' => 'int',
        'contract_cap_period' => ContractCapPeriod::class,
    ];

    /**
     * Set default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'employment_type' => 'fte',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * The member who approves this member's timesheet
     *
     * @return BelongsTo<Member, $this>
     */
    public function timesheetApprover(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'timesheet_approver_member_id');
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /**
     * @return HasMany<TimeEntry, $this>
     */
    public function timeEntries(): HasMany
    {
        return $this->hasMany(TimeEntry::class, 'member_id');
    }

    /**
     * @return HasMany<ProjectMember, $this>
     */
    public function projectMembers(): HasMany
    {
        return $this->hasMany(ProjectMember::class, 'member_id');
    }

    /**
     * Goals whose progress counts the time entries of this member.
     *
     * @return HasMany<Goal, $this>
     */
    public function goals(): HasMany
    {
        return $this->hasMany(Goal::class, 'member_id');
    }

    /**
     * Days off of this member.
     *
     * @return HasMany<MemberLeave, $this>
     */
    public function leaves(): HasMany
    {
        return $this->hasMany(MemberLeave::class, 'member_id');
    }

    /**
     * Resourcing plan lines of this member, over all projects.
     *
     * @return HasMany<ProjectAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(ProjectAllocation::class, 'member_id');
    }

    public function effectiveWeeklyCapacity(): int
    {
        return $this->weekly_capacity ?? self::DEFAULT_WEEKLY_CAPACITY;
    }

    /**
     * @return array<int, Weekday>
     */
    public function effectiveWorkingDays(): array
    {
        if ($this->working_days === null || count($this->working_days) === 0) {
            return [Weekday::Monday, Weekday::Tuesday, Weekday::Wednesday, Weekday::Thursday, Weekday::Friday];
        }

        return array_values(array_map(fn (string $day): Weekday => Weekday::from($day), $this->working_days));
    }
}
