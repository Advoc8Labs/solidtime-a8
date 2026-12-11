<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Resourcing;

use App\Models\ProjectAllocation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;

class PlanLineCollection extends ResourceCollection
{
    /**
     * @param  iterable<ProjectAllocation>  $resource
     * @param  array<string, int|null>  $billRates  Keyed by allocation ID, only needed with $showCosts
     */
    public function __construct(
        $resource,
        private readonly bool $showCosts,
        private readonly array $billRates,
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
     * @return array<int, array<string, string|bool|int|null|array<int, array<string, string|int|null>>>>
     */
    public function toArray(Request $request): array
    {
        return $this->collection->map(function (ProjectAllocation $allocation) use ($request): array {
            return (new PlanLineResource($allocation, $this->showCosts, $this->billRates[$allocation->getKey()] ?? null))
                ->toArray($request);
        })->values()->all();
    }
}
