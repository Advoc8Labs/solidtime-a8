<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasUuids;
use Database\Factories\AllocationWeekFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Planned seconds of an allocation in one ISO week. Weeks without planned time have no row.
 * Not audited on purpose: cells change very often, plan versions keep the history that matters.
 *
 * @property string $id
 * @property string $allocation_id
 * @property Carbon $week_start Monday of the week
 * @property int $seconds
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ProjectAllocation $allocation
 *
 * @method static AllocationWeekFactory factory()
 */
class AllocationWeek extends Model
{
    /** @use HasFactory<AllocationWeekFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'week_start' => 'date',
        'seconds' => 'int',
    ];

    /**
     * @return BelongsTo<ProjectAllocation, $this>
     */
    public function allocation(): BelongsTo
    {
        return $this->belongsTo(ProjectAllocation::class, 'allocation_id');
    }
}
