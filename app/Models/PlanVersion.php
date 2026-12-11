<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ClientSignoff;
use App\Enums\PlanVersionKind;
use App\Models\Concerns\CustomAuditable;
use App\Models\Concerns\HasUuids;
use Database\Factories\PlanVersionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Saved state of a project's plan: the approved baseline (number 0) or a numbered change after approval.
 * The snapshot is never changed after the version was saved.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $project_id
 * @property int $number
 * @property PlanVersionKind $kind
 * @property string|null $reason
 * @property ClientSignoff $client_signoff
 * @property array<int, array{id: string, member_id: string|null, role_label: string|null, is_tentative: bool, note: string|null, sort_order: int, weeks: array<string, int>}> $snapshot
 * @property int $total_seconds
 * @property int|null $total_billable
 * @property int|null $total_cost
 * @property string|null $created_by_member_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Organization $organization
 * @property-read Project $project
 * @property-read Member|null $createdBy
 *
 * @method static PlanVersionFactory factory()
 */
class PlanVersion extends Model implements AuditableContract
{
    use CustomAuditable;

    /** @use HasFactory<PlanVersionFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * Attributes that can not change after the version was saved. Only the client sign-off can change.
     *
     * @var list<string>
     */
    public const array IMMUTABLE_ATTRIBUTES = [
        'organization_id',
        'project_id',
        'number',
        'kind',
        'reason',
        'snapshot',
        'total_seconds',
        'total_billable',
        'total_cost',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'number' => 'int',
        'kind' => PlanVersionKind::class,
        'client_signoff' => ClientSignoff::class,
        'snapshot' => 'array',
        'total_seconds' => 'int',
        'total_billable' => 'int',
        'total_cost' => 'int',
    ];

    /**
     * Attributes to exclude from the Audit.
     *
     * @var array<string>
     */
    protected array $auditExclude = [
        'snapshot',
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
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'created_by_member_id');
    }

    protected static function booted(): void
    {
        static::updating(function (PlanVersion $version): void {
            if ($version->isDirty(self::IMMUTABLE_ATTRIBUTES)) {
                throw new \LogicException('A saved plan version can not be changed, only its client sign-off.');
            }
        });
    }
}
