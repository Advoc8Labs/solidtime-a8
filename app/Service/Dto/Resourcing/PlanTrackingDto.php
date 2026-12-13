<?php

declare(strict_types=1);

namespace App\Service\Dto\Resourcing;

use App\Enums\PlanTrackingCompare;
use App\Enums\PlanTrackingStatus;
use App\Models\PlanVersion;

/**
 * Tracking of a project's plan: planned against actual time, the status sentence and the "Needs attention" list.
 * All durations are seconds, all money is cents.
 *
 * @phpstan-type TrackingKpis array{
 *     plan_to_date_seconds: int,
 *     actual_to_date_seconds: int,
 *     total_plan_seconds: int,
 *     remaining_seconds: int,
 *     projected_finish_seconds: int,
 * }
 * @phpstan-type TrackingWeek array{
 *     week_start: string,
 *     planned_seconds: int,
 *     actual_seconds: int,
 *     baseline_seconds?: int,
 * }
 * @phpstan-type TrackingFix array{
 *     action: string,
 *     params: array<string, mixed>,
 * }
 * @phpstan-type TrackingAttentionItem array{
 *     type: string,
 *     allocation_id: string|null,
 *     member_id: string|null,
 *     member_name: string|null,
 *     role_label: string|null,
 *     weeks: list<string>,
 *     detail: string,
 *     fix: TrackingFix,
 * }
 * @phpstan-type TrackingPersonMoney array{
 *     planned_billable: int,
 *     actual_billable: int,
 *     planned_cost: int,
 *     actual_cost: int,
 *     planned_billable_to_date: int,
 *     planned_cost_to_date: int,
 * }
 * @phpstan-type TrackingPerson array{
 *     allocation_id: string|null,
 *     member_id: string|null,
 *     name: string,
 *     role_label: string|null,
 *     planned_total: int,
 *     planned_to_date: int,
 *     actual_to_date: int,
 *     variance: int,
 *     status: string,
 *     money: TrackingPersonMoney|null,
 * }
 * @phpstan-type TrackingMoney array{
 *     planned_billable: int,
 *     actual_billable: int,
 *     planned_cost: int,
 *     actual_cost: int,
 *     margin: int,
 *     planned_margin: int,
 *     planned_billable_to_date: int,
 *     planned_cost_to_date: int,
 * }
 */
readonly class PlanTrackingDto
{
    /**
     * @param  PlanTrackingCompare  $compare  Requested compare target
     * @param  PlanTrackingCompare  $comparedTo  Compare target that was used (live if the requested version does not exist)
     * @param  PlanVersion|null  $version  Plan version that was compared with, null for the live plan
     * @param  bool  $hasBaseline  Whether the project has an approved baseline (version 0)
     * @param  string  $currentWeek  Monday of the week of "today" (Y-m-d)
     * @param  TrackingKpis  $kpis
     * @param  list<TrackingWeek>  $weeks  Weekly series, sorted by week
     * @param  list<TrackingAttentionItem>  $attention
     * @param  list<TrackingPerson>  $people
     * @param  TrackingMoney|null  $money  Only if costs were requested
     */
    public function __construct(
        public PlanTrackingCompare $compare,
        public PlanTrackingCompare $comparedTo,
        public ?PlanVersion $version,
        public bool $hasBaseline,
        public string $currentWeek,
        public array $kpis,
        public PlanTrackingStatus $status,
        public string $sentence,
        public array $weeks,
        public array $attention,
        public array $people,
        public ?array $money,
    ) {}
}
