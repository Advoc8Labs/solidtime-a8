<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1\Resourcing;

use App\Http\Controllers\Api\V1\Resourcing\HolidayController;
use App\Models\Organization;
use App\Models\OrganizationHoliday;
use App\Service\BillingContract;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Unit\Endpoint\Api\V1\ApiEndpointTestAbstract;

#[UsesClass(HolidayController::class)]
class HolidayEndpointTest extends ApiEndpointTestAbstract
{
    // Index

    public function test_index_endpoint_returns_the_holidays_of_the_organization_ordered_by_date_to_any_member(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        $later = OrganizationHoliday::factory()->forOrganization($data->organization)->on(Carbon::parse('2027-12-25'))->create(['name' => 'Christmas Day']);
        $earlier = OrganizationHoliday::factory()->forOrganization($data->organization)->on(Carbon::parse('2027-01-01'))->create(['name' => 'New Year']);
        OrganizationHoliday::factory()->forOrganization(Organization::factory()->create())->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing-people.holidays.index', [$data->organization->getKey()]));

        // Assert
        $response->assertOk();
        $this->assertSame([$earlier->getKey(), $later->getKey()], collect($response->json('data'))->pluck('id')->all());
        $response->assertJsonPath('data.0.date', '2027-01-01');
        $response->assertJsonPath('data.0.name', 'New Year');
        $response->assertJsonPath('data.1.date', '2027-12-25');
    }

    public function test_index_endpoint_fails_if_user_is_not_a_member_of_the_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        $otherOrganization = Organization::factory()->create();
        OrganizationHoliday::factory()->forOrganization($otherOrganization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing-people.holidays.index', [$otherOrganization->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    // Store

    public function test_store_endpoint_creates_a_holiday_with_the_organizations_update_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing-people.holidays.store', [$data->organization->getKey()]), [
            'date' => '2027-12-25',
            'name' => 'Christmas Day',
        ]);

        // Assert
        $response->assertCreated();
        $response->assertJsonPath('data.date', '2027-12-25');
        $response->assertJsonPath('data.name', 'Christmas Day');
        $holiday = OrganizationHoliday::query()->findOrFail($response->json('data.id'));
        $this->assertSame($data->organization->getKey(), $holiday->organization_id);
        $this->assertSame('2027-12-25', $holiday->date->toDateString());
    }

    public function test_store_endpoint_fails_without_the_organizations_update_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['members:update']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing-people.holidays.store', [$data->organization->getKey()]), [
            'date' => '2027-12-25',
            'name' => 'Christmas Day',
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame(0, OrganizationHoliday::query()->count());
    }

    public function test_store_endpoint_fails_with_422_if_the_organization_already_has_a_holiday_on_the_date(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        OrganizationHoliday::factory()->forOrganization($data->organization)->on(Carbon::parse('2027-12-25'))->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing-people.holidays.store', [$data->organization->getKey()]), [
            'date' => '2027-12-25',
            'name' => 'Christmas Day',
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['date']);
        $this->assertSame(1, OrganizationHoliday::query()->whereBelongsTo($data->organization, 'organization')->count());
    }

    public function test_store_endpoint_allows_the_same_date_as_a_holiday_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        OrganizationHoliday::factory()->forOrganization(Organization::factory()->create())->on(Carbon::parse('2027-12-25'))->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing-people.holidays.store', [$data->organization->getKey()]), [
            'date' => '2027-12-25',
            'name' => 'Christmas Day',
        ]);

        // Assert
        $response->assertCreated();
    }

    public function test_store_endpoint_fails_with_invalid_data(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing-people.holidays.store', [$data->organization->getKey()]), [
            'date' => '25.12.2027',
            'name' => str_repeat('a', 256),
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['date', 'name']);
    }

    public function test_store_endpoint_fails_if_required_fields_are_missing(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing-people.holidays.store', [$data->organization->getKey()]), []);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['date', 'name']);
    }

    public function test_store_endpoint_fails_if_the_organization_is_blocked(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        $this->partialMock(BillingContract::class, function (MockInterface $mock): void {
            $mock->shouldReceive('isBlocked')->andReturn(true);
        });
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing-people.holidays.store', [$data->organization->getKey()]), [
            'date' => '2027-12-25',
            'name' => 'Christmas Day',
        ]);

        // Assert
        $response->assertStatus(400);
        $this->assertSame(0, OrganizationHoliday::query()->count());
    }

    // Destroy

    public function test_destroy_endpoint_deletes_a_holiday_with_the_organizations_update_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        $holiday = OrganizationHoliday::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.resourcing-people.holidays.destroy', [$data->organization->getKey(), $holiday->getKey()]));

        // Assert
        $response->assertNoContent();
        $this->assertDatabaseMissing(OrganizationHoliday::class, ['id' => $holiday->getKey()]);
    }

    public function test_destroy_endpoint_fails_without_the_organizations_update_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['members:update']);
        $holiday = OrganizationHoliday::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.resourcing-people.holidays.destroy', [$data->organization->getKey(), $holiday->getKey()]));

        // Assert
        $response->assertForbidden();
        $this->assertDatabaseHas(OrganizationHoliday::class, ['id' => $holiday->getKey()]);
    }

    public function test_destroy_endpoint_fails_if_the_holiday_belongs_to_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        $otherData = $this->createUserWithPermission(['organizations:update']);
        $holiday = OrganizationHoliday::factory()->forOrganization($otherData->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.resourcing-people.holidays.destroy', [$data->organization->getKey(), $holiday->getKey()]));

        // Assert
        $response->assertForbidden();
        $this->assertDatabaseHas(OrganizationHoliday::class, ['id' => $holiday->getKey()]);
    }
}
