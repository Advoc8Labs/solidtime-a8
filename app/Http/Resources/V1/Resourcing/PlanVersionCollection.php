<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Resourcing;

use App\Models\PlanVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;

class PlanVersionCollection extends ResourceCollection
{
    /**
     * @param  iterable<PlanVersion>  $resource
     */
    public function __construct(
        $resource,
        private readonly bool $showCosts,
    ) {
        parent::__construct($resource);
    }

    protected function collects(): ?string
    {
        return null;
    }

    /**
     * Transform the resource collection into an array.
     *
     * @return array<int, array<string, mixed>>
     */
    public function toArray(Request $request): array
    {
        return $this->collection->map(function (PlanVersion $version) use ($request): array {
            return (new PlanVersionResource($version, $this->showCosts))->toArray($request);
        })->values()->all();
    }
}
