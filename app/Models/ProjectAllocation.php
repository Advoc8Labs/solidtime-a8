<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\CustomAuditable;
use App\Models\Concerns\HasUuids;
use Database\Factories\ProjectAllocationFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A line of a project's resourcing plan: planned time of one person, or of a role that is not assigned yet.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $project_id
 * @property string|null $member_id Null for a role-only line
 * @property string|null $role_label
 * @property bool $is_tentative
 * @property string|null $note
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Organization $organization
 * @property-read Project $project
 * @property-read Member|null $member
 * @property-read Collection<int, AllocationWeek> $weeks
 *
 * @method static ProjectAllocationFactory factory()
 */
class ProjectAllocation extends Model implements AuditableContract
{
    use CustomAuditable;

    /** @use HasFactory<ProjectAllocationFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'is_tentative' => 'bool',
        'sort_order' => 'int',
    ];

    /**
     * Set default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_tentative' => false,
        'sort_order' => 0,
    ];

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /**
     * @return HasMany<AllocationWeek, $this>
     */
    public function weeks(): HasMany
    {
        return $this->hasMany(AllocationWeek::class, 'allocation_id')->orderBy('week_start');
    }

    public function isRoleOnly(): bool
    {
        return $this->member_id === null;
    }
}
