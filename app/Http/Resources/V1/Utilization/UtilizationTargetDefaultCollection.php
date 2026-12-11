<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Utilization;

use Illuminate\Http\Resources\Json\ResourceCollection;

class UtilizationTargetDefaultCollection extends ResourceCollection
{
    /**
     * The resource that this resource collects.
     *
     * @var string
     */
    public $collects = UtilizationTargetDefaultResource::class;
}
