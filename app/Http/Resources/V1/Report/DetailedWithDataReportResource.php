<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Report;

use App\Enums\CurrencyFormat;
use App\Enums\DateFormat;
use App\Enums\IntervalFormat;
use App\Enums\NumberFormat;
use App\Enums\TimeFormat;
use App\Http\Resources\V1\BaseResource;
use App\Models\Report;
use App\Service\CurrencyService;
use Illuminate\Http\Request;

/**
 * @property Report $resource
 *
 * @phpstan-type Data array{
 *          grouped_type: string|null,
 *          grouped_data: null|array<array{
 *              key: string|null,
 *              description: string|null,
 *              color: string|null,
 *              seconds: int,
 *              cost: int|null,
 *              grouped_type: string|null,
 *              grouped_data: null|array<array{
 *                  key: string|null,
 *                  description: string|null,
 *                  color: string|null,
 *                  seconds: int,
 *                  cost: int|null,
 *                  grouped_type: null,
 *                  grouped_data: null
 *              }>
 *          }>,
 *          seconds: int,
 *          cost: int|null
 *    }
 */
class DetailedWithDataReportResource extends BaseResource
{
    /**
     * @var Data
     */
    private array $data;

    /**
     * @var Data
     */
    private array $historyData;

    /**
     * @param  Data  $data
     * @param  Data  $historyData
     */
    public function __construct(Report $resource, array $data, array $historyData)
    {
        parent::__construct($resource);
        $this->data = $data;
        $this->historyData = $historyData;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, string|bool|int|null|Data|array<string, string|bool|int|null|array<int, string>|array<string, string|bool|int|null>>>
     */
    public function toArray(Request $request): array
    {
        $currencyService = app(CurrencyService::class);

        return [
            /** Name */
            'name' => $this->resource->name,
            /** Description */
            'description' => $this->resource->description,
            /** @var string|null $public_until Date until the report is public */
            'public_until' => $this->formatDateTime($this->resource->public_until),
            /** Currency code (ISO 4217) */
            'currency' => $this->resource->organization->currency,
            /** @var NumberFormat $number_format Number format */
            'number_format' => $this->resource->organization->number_format->value,
            /** @var CurrencyFormat $currency_format Currency format */
            'currency_format' => $this->resource->organization->currency_format->value,
            /** @var string $currency_symbol Currency symbol */
            'currency_symbol' => $currencyService->getCurrencySymbol($this->resource->organization->currency),
            /** @var DateFormat $date_format Date format */
            'date_format' => $this->resource->organization->date_format->value,
            /** @var IntervalFormat $interval_format Interval format */
            'interval_format' => $this->resource->organization->interval_format->value,
            /** @var TimeFormat $time_format Time format */
            'time_format' => $this->resource->organization->time_format->value,
            'properties' => [
                /** Type of first grouping */
                'group' => $this->resource->properties->group->value,
                /** Type of second grouping */
                'sub_group' => $this->resource->properties->subGroup->value,
                /** Type of grouping of the historic aggregation (time chart) */
                'history_group' => $this->resource->properties->historyGroup->value,
                /** Start date of the report */
                'start' => $this->formatDateTime($this->resource->properties->start),
                /** End date of the report */
                'end' => $this->formatDateTime($this->resource->properties->end),
                /** A8: Timezone the report was created in, so the public page can show its date range as the creator saw it */
                'timezone' => $this->resource->properties->timezone,
                /**
                 * A8: Summary of the saved filters, so the public page can say what the report includes.
                 * Counts only, no ids or names.
                 *
                 * @var array{
                 *     billable: bool|null,
                 *     time_entry_type: string|null,
                 *     tag_match_type: string|null,
                 *     rounding_type: string|null,
                 *     rounding_minutes: int|null,
                 *     member_count: int,
                 *     project_count: int,
                 *     client_count: int,
                 *     task_count: int,
                 *     tag_count: int
                 * } $filters
                 */
                'filters' => [
                    'billable' => $this->resource->properties->billable,
                    'time_entry_type' => $this->resource->properties->timeEntryType?->value,
                    'tag_match_type' => $this->resource->properties->tagMatchType?->value,
                    'rounding_type' => $this->resource->properties->roundingType?->value,
                    'rounding_minutes' => $this->resource->properties->roundingMinutes,
                    'member_count' => $this->resource->properties->memberIds?->count() ?? 0,
                    'project_count' => $this->resource->properties->projectIds?->count() ?? 0,
                    'client_count' => $this->resource->properties->clientIds?->count() ?? 0,
                    'task_count' => $this->resource->properties->taskIds?->count() ?? 0,
                    'tag_count' => $this->resource->properties->tagIds?->count() ?? 0,
                ],
            ],
            /** @var array{
             *        grouped_type: string|null,
             *        grouped_data: null|array<array{
             *            key: string|null,
             *            description: string|null,
             *            color: string|null,
             *            seconds: int,
             *            cost: int,
             *            grouped_type: string|null,
             *            grouped_data: null|array<array{
             *                key: string|null,
             *                description: string|null,
             *                color: string|null,
             *                seconds: int,
             *                cost: int,
             *                grouped_type: null,
             *                grouped_data: null
             *            }>
             *        }>,
             *        seconds: int,
             *        cost: int
             *  } $data Aggregated data
             */
            'data' => $this->data,
            /** @var array{
             *        grouped_type: string|null,
             *        grouped_data: null|array<array{
             *            key: string|null,
             *            description: string|null,
             *            seconds: int,
             *            cost: int,
             *            grouped_type: string|null,
             *            grouped_data: null|array<array{
             *                key: string|null,
             *                description: string|null,
             *                seconds: int,
             *                cost: int,
             *                grouped_type: null,
             *                grouped_data: null
             *            }>
             *        }>,
             *        seconds: int,
             *        cost: int
             *  } $history_data Historic aggregated data
             */
            'history_data' => $this->historyData,
        ];
    }
}
