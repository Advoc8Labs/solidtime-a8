<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Resourcing;

use App\Http\Controllers\Api\V1\Controller;
use App\Http\Requests\V1\Resourcing\HolidayStoreRequest;
use App\Http\Resources\V1\Resourcing\HolidayCollection;
use App\Http\Resources\V1\Resourcing\HolidayResource;
use App\Models\Organization;
use App\Models\OrganizationHoliday;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class HolidayController extends Controller
{
    /**
     * @throws AuthorizationException
     */
    private function checkHolidayBelongsToOrganization(Organization $organization, OrganizationHoliday $holiday): void
    {
        if ($holiday->organization_id !== $organization->id) {
            throw new AuthorizationException('Holiday does not belong to organization');
        }
    }

    /**
     * Get the holidays of the organization
     *
     * Returns all public holidays of the organization, ordered by date. Every member can see them.
     *
     * @throws AuthorizationException
     *
     * @operationId getHolidays
     */
    public function index(Organization $organization): HolidayCollection
    {
        // Every member of the organization may see the holidays, the membership is checked by the route middleware
        $this->member($organization);

        $holidays = OrganizationHoliday::query()
            ->whereBelongsTo($organization, 'organization')
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        return new HolidayCollection($holidays);
    }

    /**
     * Create a holiday
     *
     * An organization can have only one holiday per date.
     *
     * @throws AuthorizationException|ValidationException
     *
     * @operationId createHoliday
     */
    public function store(Organization $organization, HolidayStoreRequest $request): JsonResponse
    {
        $this->checkPermission($organization, 'organizations:update');

        $holiday = new OrganizationHoliday;
        $holiday->organization()->associate($organization);
        $holiday->date = $request->getDate();
        $holiday->name = $request->getName();
        try {
            $holiday->save();
        } catch (UniqueConstraintViolationException) {
            // A concurrent request created a holiday on the same date after the validation
            throw ValidationException::withMessages([
                'date' => [__('validation.holiday_date_already_exists')],
            ]);
        }

        return (new HolidayResource($holiday))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Delete a holiday
     *
     * @throws AuthorizationException
     *
     * @operationId deleteHoliday
     */
    public function destroy(Organization $organization, OrganizationHoliday $holiday): JsonResponse
    {
        $this->checkPermission($organization, 'organizations:update');
        $this->checkHolidayBelongsToOrganization($organization, $holiday);

        $holiday->delete();

        return response()->json(null, 204);
    }
}
