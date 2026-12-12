<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A8: the weekly utilization email of an organization was sent for a week (one row per organization and week).
 *
 * @property string $id
 * @property string $organization_id
 * @property Carbon $period_start Monday of the week, in the organization timezone
 * @property Carbon $sent_at
 * @property int $recipient_count
 * @property-read Organization $organization
 */
class UtilizationDigestDelivery extends Model
{
    use HasUuids;

    public $timestamps = false;

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'period_start' => 'date',
        'sent_at' => 'datetime',
        'recipient_count' => 'integer',
    ];

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }
}
