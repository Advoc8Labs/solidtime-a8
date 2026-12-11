<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Resourcing;

use Illuminate\Http\Resources\Json\ResourceCollection;

class HolidayCollection extends ResourceCollection
{
    /**
     * The resource that this resource collects.
     *
     * @var string
     */
    public $collects = HolidayResource::class;
}
