<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Timesheet;

use Illuminate\Http\Resources\Json\ResourceCollection;

class TimesheetReviewEntryCollection extends ResourceCollection
{
    /**
     * The resource that this resource collects.
     *
     * @var string
     */
    public $collects = TimesheetReviewEntryResource::class;
}
