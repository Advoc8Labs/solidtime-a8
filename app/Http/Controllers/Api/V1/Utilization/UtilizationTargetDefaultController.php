<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Utilization;

use App\Http\Controllers\Api\V1\Controller;
use App\Http\Requests\V1\Utilization\UtilizationTargetDefaultStoreRequest;
use App\Http\Requests\V1\Utilization\UtilizationTargetDefaultUpdateRequest;
use App\Http\Resources\V1\Utilization\UtilizationTargetDefaultCollection;
use App\Http\Resources\V1\Utilization\UtilizationTargetDefaultResource;
use App\Models\Organization;
use App\Models\UtilizationTargetDefault;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class UtilizationTargetDefaultController extends Controller
{
    /**
     * @throws AuthorizationException
     */
    private function checkDefaultBelongsToOrganization(Organization $organization, UtilizationTargetDefault $utilizationTargetDefault): void
    {
        if ($utilizationTargetDefault->organization_id !== $organization->id) {
            throw new AuthorizationException('Utilization target default does not belong to organization');
        }
    }

    /**
     * Saves the default, a concurrent request that created the same kind and value after the validation is reported like the validation does.
     *
     * @throws ValidationException
     */
    private function save(UtilizationTargetDefault $utilizationTargetDefault): void
    {
        try {
            $utilizationTargetDefault->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'value' => [__('validation.utilization_target_default_already_exists')],
            ]);
        }
    }

    /**
     * Get the utilization target defaults of the organization
     *
     * Default billable utilization targets by job title, department or employment type, ordered by kind and value.
     * A member's own target wins over the defaults, then job title, department and employment type in this order.
     *
     * @throws AuthorizationException
     *
     * @operationId getUtilizationTargetDefaults
     */
    public function index(Organization $organization): UtilizationTargetDefaultCollection
    {
        $this->checkPermission($organization, 'organizations:view');

        $defaults = UtilizationTargetDefault::query()
            ->whereBelongsTo($organization, 'organization')
            ->orderBy('kind')
            ->orderByRaw('LOWER(value)')
            ->orderBy('id')
            ->get();

        return new UtilizationTargetDefaultCollection($defaults);
    }

    /**
     * Create a utilization target default
     *
     * An organization can have only one default per kind and value (ignoring case).
     *
     * @throws AuthorizationException|ValidationException
     *
     * @operationId createUtilizationTargetDefault
     */
    public function store(Organization $organization, UtilizationTargetDefaultStoreRequest $request): JsonResponse
    {
        $this->checkPermission($organization, 'organizations:update');

        $utilizationTargetDefault = new UtilizationTargetDefault;
        $utilizationTargetDefault->organization()->associate($organization);
        $utilizationTargetDefault->kind = $request->getKind();
        $utilizationTargetDefault->value = $request->getValue();
        $utilizationTargetDefault->target = $request->getTarget();
        $this->save($utilizationTargetDefault);

        return (new UtilizationTargetDefaultResource($utilizationTargetDefault))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Update a utilization target default
     *
     * Fields that are not part of the request keep their value.
     *
     * @throws AuthorizationException|ValidationException
     *
     * @operationId updateUtilizationTargetDefault
     */
    public function update(Organization $organization, UtilizationTargetDefault $utilizationTargetDefault, UtilizationTargetDefaultUpdateRequest $request): UtilizationTargetDefaultResource
    {
        $this->checkPermission($organization, 'organizations:update');
        $this->checkDefaultBelongsToOrganization($organization, $utilizationTargetDefault);

        if ($request->has('kind')) {
            $utilizationTargetDefault->kind = $request->getKind();
        }
        // Without a new value the stored value is normalized for the new kind (employment types are lower case)
        $value = $request->has('value') ? $request->getValue() : $utilizationTargetDefault->value;
        $utilizationTargetDefault->value = $request->normalizeValue($utilizationTargetDefault->kind, $value);
        if ($request->has('target')) {
            $utilizationTargetDefault->target = $request->getTarget();
        }
        $this->save($utilizationTargetDefault);

        return new UtilizationTargetDefaultResource($utilizationTargetDefault);
    }

    /**
     * Delete a utilization target default
     *
     * @throws AuthorizationException
     *
     * @operationId deleteUtilizationTargetDefault
     */
    public function destroy(Organization $organization, UtilizationTargetDefault $utilizationTargetDefault): JsonResponse
    {
        $this->checkPermission($organization, 'organizations:update');
        $this->checkDefaultBelongsToOrganization($organization, $utilizationTargetDefault);

        $utilizationTargetDefault->delete();

        return response()->json(null, 204);
    }
}
