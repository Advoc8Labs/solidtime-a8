<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CurrencyFormat;
use App\Enums\DateFormat;
use App\Enums\IntervalFormat;
use App\Enums\NumberFormat;
use App\Enums\TimeFormat;
use App\Models\Concerns\CustomAuditable;
use App\Models\Concerns\HasUuids;
use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * @property string $id
 * @property string $name
 * @property bool $personal_team
 * @property string $currency
 * @property int|null $billable_rate
 * @property string $user_id
 * @property bool $employees_can_see_billable_rates
 * @property bool $employees_can_manage_tasks
 * @property bool $prevent_overlapping_time_entries
 * @property bool $breaks_enabled
 * @property bool $utilization_digest_enabled
 * @property int $plan_variance_threshold A8: plan vs actual tolerance in percent (flag outside ±)
 * @property int $utilization_amber_points A8: utilization amber band in points under the target
 * @property string $timezone IANA timezone of organization-level scheduled jobs (A8)
 * @property-read Collection<int, UtilizationTargetDefault> $utilizationTargetDefaults
 * @property User $owner
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Collection<int, User> $users
 * @property Collection<int, User> $realUsers
 * @property-read Collection<int, OrganizationInvitation> $organizationInvitations
 * @property-read Collection<int, Import> $imports
 * @property-read Collection<int, Export> $exports
 * @property-read Collection<int, OrganizationHoliday> $holidays
 * @property Member $membership
 * @property NumberFormat $number_format
 * @property CurrencyFormat $currency_format
 * @property DateFormat $date_format
 * @property IntervalFormat $interval_format
 * @property TimeFormat $time_format
 *
 * @method static OrganizationFactory factory()
 */
class Organization extends Model implements AuditableContract
{
    /** A8: timezone of new organizations */
    public const string DEFAULT_TIMEZONE = 'America/New_York';

    /** A8: plan vs actual, flag projects more than this many percent over or under the plan */
    public const int DEFAULT_PLAN_VARIANCE_THRESHOLD = 10;

    /** A8: utilization, amber up to this many points under the target, red further under */
    public const int DEFAULT_UTILIZATION_AMBER_POINTS = 10;

    use CustomAuditable;

    /** @use HasFactory<OrganizationFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'name' => 'string',
        'personal_team' => 'boolean',
        'currency' => 'string',
        'employees_can_see_billable_rates' => 'boolean',
        'employees_can_manage_tasks' => 'boolean',
        'prevent_overlapping_time_entries' => 'boolean',
        'breaks_enabled' => 'boolean',
        'utilization_digest_enabled' => 'boolean',
        'plan_variance_threshold' => 'int',
        'utilization_amber_points' => 'int',
        'timezone' => 'string',
        'number_format' => NumberFormat::class,
        'currency_format' => CurrencyFormat::class,
        'date_format' => DateFormat::class,
        'interval_format' => IntervalFormat::class,
        'time_format' => TimeFormat::class,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'personal_team',
    ];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'utilization_digest_enabled' => false,
        'plan_variance_threshold' => self::DEFAULT_PLAN_VARIANCE_THRESHOLD,
        'utilization_amber_points' => self::DEFAULT_UTILIZATION_AMBER_POINTS,
        'timezone' => self::DEFAULT_TIMEZONE,
    ];

    public function getAuditOwnerOrganizationId(): ?string
    {
        return $this->getKey();
    }

    protected function isAuditOwnerOfItself(): bool
    {
        return true;
    }

    /**
     * Get all the users that belong to the team.
     *
     * @return BelongsToMany<User, $this, Member, 'membership'>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, Member::class)
            ->withPivot([
                'id',
                'role',
                'billable_rate',
            ])
            ->withTimestamps()
            ->as('membership');
    }

    /**
     * Get the owner of the team.
     *
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return HasMany<Member, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(Member::class);
    }

    /**
     * @return BelongsToMany<User, $this, Member, 'membership'>
     */
    public function realUsers(): BelongsToMany
    {
        return $this->users()
            ->where('is_placeholder', false);
    }

    /**
     * @return HasMany<OrganizationInvitation, $this>
     */
    public function organizationInvitations(): HasMany
    {
        return $this->hasMany(OrganizationInvitation::class, 'organization_id');
    }

    /**
     * @return HasMany<Import, $this>
     */
    public function imports(): HasMany
    {
        return $this->hasMany(Import::class, 'organization_id');
    }

    /**
     * @return HasMany<Export, $this>
     */
    public function exports(): HasMany
    {
        return $this->hasMany(Export::class, 'organization_id');
    }

    /**
     * Find a model by its primary key or throw an exception.
     *
     * @param  array<int, string>  $columns
     *
     * @throws ModelNotFoundException<Model>
     */
    public static function findOrFail(string $id, array $columns = ['*']): Model
    {
        if (! Str::isUuid($id)) {
            throw (new ModelNotFoundException)->setModel(
                self::class, $id
            );
        }

        return parent::findOrFail($id, $columns);
    }

    /**
     * Public holidays, they reduce the capacity of FTE members.
     *
     * @return HasMany<OrganizationHoliday, $this>
     */
    public function holidays(): HasMany
    {
        return $this->hasMany(OrganizationHoliday::class, 'organization_id');
    }

    /**
     * Default utilization targets by job title, department or employment type.
     *
     * @return HasMany<UtilizationTargetDefault, $this>
     */
    public function utilizationTargetDefaults(): HasMany
    {
        return $this->hasMany(UtilizationTargetDefault::class, 'organization_id');
    }
}
