<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UtilizationTargetKind;
use App\Models\Concerns\CustomAuditable;
use App\Models\Concerns\HasUuids;
use Database\Factories\UtilizationTargetDefaultFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Default billable utilization target of an organization for a job title, department or employment type.
 *
 * @property string $id
 * @property string $organization_id
 * @property UtilizationTargetKind $kind
 * @property string $value
 * @property int $target Percent of available capacity
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Organization $organization
 *
 * @method static UtilizationTargetDefaultFactory factory()
 */
class UtilizationTargetDefault extends Model implements AuditableContract
{
    use CustomAuditable;

    /** @use HasFactory<UtilizationTargetDefaultFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'kind' => UtilizationTargetKind::class,
        'target' => 'integer',
    ];

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }
}
