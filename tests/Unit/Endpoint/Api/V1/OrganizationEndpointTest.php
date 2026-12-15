<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\Role;
use App\Events\AfterCreateOrganization;
use App\Http\Controllers\Api\V1\OrganizationController;
use App\Models\Member;
use App\Models\Organization;
use App\Models\TimeEntry;
use App\Service\BillableRateService;
use App\Service\IpLookup\IpLookupResponseDto;
use App\Service\IpLookup\IpLookupServiceContract;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Passport\Passport;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\UsesClass;

#[UsesClass(OrganizationController::class)]
class OrganizationEndpointTest extends ApiEndpointTestAbstract
{
    public function test_show_endpoint_fails_with_not_found_if_id_is_not_uuid(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:view',
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.organizations.show', ['not-uuid']));

        // Assert
        $response->assertNotFound();
    }

    public function test_show_endpoint_fails_if_user_has_no_permission_to_view_organizations(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.organizations.show', [$data->organization->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_show_endpoint_returns_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:view',
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.organizations.show', [$data->organization->getKey()]));

        // Assert
        $response->assertStatus(200);
        $response->assertJsonPath('data.id', $data->organization->getKey());
    }

    public function test_show_endpoint_shows_billable_rate_for_members_with_role_employee_if_organization_allows_it(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $data->organization->employees_can_see_billable_rates = true;
        $data->organization->billable_rate = 100;
        $data->organization->save();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.organizations.show', [$data->organization->getKey()]));

        // Assert
        $response->assertStatus(200);
        $response->assertJsonPath('data.billable_rate', 100);
    }

    public function test_show_endpoint_does_not_show_billable_rate_for_members_with_role_employee_if_organization_does_not_allow_it(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $data->organization->employees_can_see_billable_rates = false;
        $data->organization->billable_rate = 100;
        $data->organization->save();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.organizations.show', [$data->organization->getKey()]));

        // Assert
        $response->assertStatus(200);
        $response->assertJsonPath('data.billable_rate', null);
    }

    public function test_store_endpoint_creates_new_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        $organizationFake = Organization::factory()->make();
        Event::fake([
            AfterCreateOrganization::class,
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.organizations.store'), [
            'name' => $organizationFake->name,
        ]);

        // Assert
        $response->assertStatus(201);
        $response->assertJson(fn (AssertableJson $json) => $json
            ->has('data')
            ->where('data.name', $organizationFake->name)
            ->where('data.is_personal', false)
            ->where('data.currency', config('app.localization.default_currency'))
            ->where('data.utilization_digest_enabled', false)
            ->where('data.timezone', 'America/New_York')
            ->etc()
        );

        /** @var Organization $newOrganization */
        $newOrganization = Organization::query()->where('name', $organizationFake->name)->firstOrFail();
        $this->assertTrue($newOrganization->owner->is($data->user));
        $this->assertSame($newOrganization->getKey(), $data->user->fresh()->current_team_id);
        $this->assertDatabaseHas(Member::class, [
            'organization_id' => $newOrganization->getKey(),
            'user_id' => $data->user->getKey(),
            'role' => Role::Owner->value,
        ]);
        Event::assertDispatched(AfterCreateOrganization::class, function (AfterCreateOrganization $event) use ($newOrganization): bool {
            return $event->organization->is($newOrganization);
        });
    }

    public function test_store_endpoint_uses_ip_lookup_currency_for_new_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        $this->mock(IpLookupServiceContract::class, function (MockInterface $mock): void {
            $mock->shouldReceive('lookup')
                ->once()
                ->andReturn(new IpLookupResponseDto(null, null, 'USD'));
        });
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.organizations.store'), [
            'name' => 'Test Organization',
        ]);

        // Assert
        $response->assertStatus(201);
        $response->assertJsonPath('data.currency', 'USD');
        $this->assertDatabaseHas(Organization::class, [
            'name' => 'Test Organization',
            'currency' => 'USD',
            'user_id' => $data->user->getKey(),
            'personal_team' => false,
        ]);
    }

    public function test_store_endpoint_fails_if_name_is_missing(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.organizations.store'), []);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['name']);
        $this->assertDatabaseCount(Organization::class, 1);
    }

    public function test_store_endpoint_fails_if_name_is_not_a_string(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.organizations.store'), [
            'name' => ['Test Organization'],
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['name']);
        $this->assertDatabaseCount(Organization::class, 1);
    }

    public function test_store_endpoint_fails_if_name_is_too_long(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.organizations.store'), [
            'name' => str_repeat('a', 256),
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['name']);
        $this->assertDatabaseCount(Organization::class, 1);
    }

    public function test_update_endpoint_fails_if_user_has_no_permission_to_update_organizations(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        $this->assertBillableRateServiceIsUnused();
        $organizationFake = Organization::factory()->make();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'name' => $organizationFake->name,
        ]);

        // Assert
        $response->assertForbidden();
    }

    public function test_update_endpoint_can_update_the_organization_name(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        $this->assertBillableRateServiceIsUnused();
        $organizationFake = Organization::factory()->make();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'name' => $organizationFake->name,
            'billable_rate' => null,
        ]);

        // Assert
        $response->assertStatus(200);
        $this->assertDatabaseHas(Organization::class, [
            'name' => $organizationFake->name,
        ]);
    }

    public function test_update_endpoint_can_update_formats(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        $this->assertBillableRateServiceIsUnused();
        $organizationFake = Organization::factory()->make();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'name' => $organizationFake->name,
            'number_format' => $organizationFake->number_format->value,
            'currency_format' => $organizationFake->currency_format->value,
            'date_format' => $organizationFake->date_format->value,
            'interval_format' => $organizationFake->interval_format->value,
            'time_format' => $organizationFake->time_format->value,
        ]);

        // Assert
        $response->assertStatus(200);
        $response->assertJson([
            'data' => [
                'id' => $data->organization->getKey(),
                'number_format' => $organizationFake->number_format->value,
                'currency_format' => $organizationFake->currency_format->value,
                'date_format' => $organizationFake->date_format->value,
                'interval_format' => $organizationFake->interval_format->value,
                'time_format' => $organizationFake->time_format->value,
            ],
        ]);
        $this->assertDatabaseHas(Organization::class, [
            'name' => $organizationFake->name,
            'number_format' => $organizationFake->number_format,
            'currency_format' => $organizationFake->currency_format,
            'date_format' => $organizationFake->date_format,
            'interval_format' => $organizationFake->interval_format,
            'time_format' => $organizationFake->time_format,
        ]);
    }

    public function test_update_endpoint_can_update_billable_rate_of_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        $this->assertBillableRateServiceIsUnused();
        $organizationFake = Organization::factory()->make();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'billable_rate' => $organizationFake->billable_rate,
        ]);

        // Assert
        $response->assertStatus(200);
        $response->assertJson([
            'data' => [
                'id' => $data->organization->getKey(),
                'name' => $data->organization->name,
                'billable_rate' => $organizationFake->billable_rate,
            ],
        ]);
        $this->assertDatabaseHas(Organization::class, [
            'id' => $data->organization->getKey(),
            'name' => $data->organization->name,
            'billable_rate' => $organizationFake->billable_rate,
        ]);
    }

    public function test_update_endpoint_can_update_the_setting_employees_can_see_billable_rates(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        $this->assertBillableRateServiceIsUnused();
        $data->organization->employees_can_see_billable_rates = false;
        $data->organization->save();
        $organizationFake = Organization::factory()->make();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'name' => $organizationFake->name,
            'employees_can_see_billable_rates' => true,
        ]);

        // Assert
        $response->assertStatus(200);
        $this->assertDatabaseHas(Organization::class, [
            'name' => $organizationFake->name,
            'employees_can_see_billable_rates' => true,
        ]);
    }

    public function test_update_endpoint_can_update_the_setting_breaks_enabled(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        $data->organization->breaks_enabled = true;
        $data->organization->save();
        $this->assertBillableRateServiceIsUnused();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'breaks_enabled' => false,
        ]);

        // Assert
        $response->assertStatus(200);
        $response->assertJsonPath('data.breaks_enabled', false);
        $this->assertDatabaseHas(Organization::class, [
            'id' => $data->organization->getKey(),
            'breaks_enabled' => false,
        ]);
    }

    public function test_update_endpoint_can_enable_and_disable_the_utilization_digest(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        $this->assertBillableRateServiceIsUnused();
        Passport::actingAs($data->user);

        // Act
        $responseEnable = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'utilization_digest_enabled' => true,
        ]);
        $this->assertTrue($data->organization->refresh()->utilization_digest_enabled);
        $responseDisable = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'utilization_digest_enabled' => false,
        ]);

        // Assert
        $responseEnable->assertStatus(200);
        $responseEnable->assertJsonPath('data.utilization_digest_enabled', true);
        $responseDisable->assertStatus(200);
        $responseDisable->assertJsonPath('data.utilization_digest_enabled', false);
        $this->assertFalse($data->organization->refresh()->utilization_digest_enabled);
    }

    public function test_update_endpoint_keeps_the_utilization_digest_setting_if_it_is_not_part_of_the_request(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        $data->organization->utilization_digest_enabled = true;
        $data->organization->save();
        $this->assertBillableRateServiceIsUnused();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'name' => 'Renamed',
        ]);

        // Assert
        $response->assertStatus(200);
        $response->assertJsonPath('data.utilization_digest_enabled', true);
        $this->assertTrue($data->organization->refresh()->utilization_digest_enabled);
    }

    public function test_update_endpoint_fails_if_the_utilization_digest_setting_is_not_a_boolean(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        $this->assertBillableRateServiceIsUnused();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'utilization_digest_enabled' => 'weekly',
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['utilization_digest_enabled']);
    }

    public function test_update_endpoint_fails_to_enable_the_utilization_digest_for_employees(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->assertBillableRateServiceIsUnused();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'utilization_digest_enabled' => true,
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertFalse($data->organization->refresh()->utilization_digest_enabled);
    }

    public function test_update_endpoint_can_change_the_organization_timezone(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        $this->assertBillableRateServiceIsUnused();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'timezone' => 'Europe/London',
        ]);

        // Assert
        $response->assertStatus(200);
        $response->assertJsonPath('data.timezone', 'Europe/London');
        $this->assertSame('Europe/London', $data->organization->refresh()->timezone);
    }

    public function test_update_endpoint_keeps_the_organization_timezone_if_it_is_not_part_of_the_request(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        $data->organization->timezone = 'America/Los_Angeles';
        $data->organization->save();
        $this->assertBillableRateServiceIsUnused();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'name' => 'Renamed',
        ]);

        // Assert
        $response->assertStatus(200);
        $response->assertJsonPath('data.timezone', 'America/Los_Angeles');
    }

    public function test_update_endpoint_fails_if_the_organization_timezone_is_invalid(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        $this->assertBillableRateServiceIsUnused();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'timezone' => 'Mars/Olympus_Mons',
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['timezone']);
        $this->assertSame('America/New_York', $data->organization->refresh()->timezone);
    }

    public function test_update_endpoint_fails_to_change_the_organization_timezone_for_employees(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->assertBillableRateServiceIsUnused();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'timezone' => 'Europe/London',
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame('America/New_York', $data->organization->refresh()->timezone);
    }

    public function test_show_endpoint_returns_the_utilization_digest_setting_disabled_by_default(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.organizations.show', [$data->organization->getKey()]));

        // Assert
        $response->assertStatus(200);
        $response->assertJsonPath('data.utilization_digest_enabled', false);
    }

    public function test_show_endpoint_returns_whether_the_server_sends_the_scheduled_emails(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);
        config([
            'scheduling.tasks.timesheet_send_reminders' => false,
            'scheduling.tasks.utilization_send_digest' => true,
        ]);

        // Act
        $response = $this->getJson(route('api.v1.organizations.show', [$data->organization->getKey()]));

        // Assert
        $response->assertStatus(200);
        $response->assertJsonPath('data.timesheet_reminders_scheduled', false);
        $response->assertJsonPath('data.utilization_digest_scheduled', true);
    }

    public function test_show_endpoint_returns_breaks_enabled_setting_for_members_with_role_employee(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $data->organization->breaks_enabled = false;
        $data->organization->save();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.organizations.show', [$data->organization->getKey()]));

        // Assert
        $response->assertStatus(200);
        $response->assertJsonPath('data.breaks_enabled', false);
    }

    public function test_update_endpoint_can_update_billable_rate_of_organization_and_update_time_entries(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        $billableRate = 111;
        $organizationFake = Organization::factory()->billableRate($billableRate)->make();
        $this->mock(BillableRateService::class, function (MockInterface $mock) use ($data, $billableRate): void {
            $mock->shouldReceive('updateTimeEntriesBillableRateForOrganization')
                ->once()
                ->withArgs(fn (Organization $organization) => $organization->is($data->organization) && $organization->billable_rate === $billableRate);
        });
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'name' => $organizationFake->name,
            'billable_rate' => $organizationFake->billable_rate,
            'update_existing_time_entries' => true,
        ]);

        // Assert
        $response->assertStatus(200);
        $this->assertDatabaseHas(Organization::class, [
            'name' => $organizationFake->name,
            'billable_rate' => $organizationFake->billable_rate,
        ]);
    }

    public function test_update_endpoint_can_update_the_currency_of_the_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        $this->assertBillableRateServiceIsUnused();
        $data->organization->currency = 'EUR';
        $data->organization->save();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'name' => $data->organization->name,
            'currency' => 'USD',
        ]);

        // Assert
        $response->assertStatus(200);
        $response->assertJsonPath('data.currency', 'USD');
        $this->assertDatabaseHas(Organization::class, [
            'id' => $data->organization->getKey(),
            'currency' => 'USD',
        ]);
    }

    public function test_update_endpoint_fails_if_currency_is_invalid(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        $this->assertBillableRateServiceIsUnused();
        $data->organization->currency = 'EUR';
        $data->organization->save();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'name' => $data->organization->name,
            'currency' => 'NOT_A_CURRENCY',
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['currency']);
        $this->assertDatabaseHas(Organization::class, [
            'id' => $data->organization->getKey(),
            'currency' => 'EUR',
        ]);
    }

    public function test_delete_endpoint_if_user_does_not_have_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.organizations.destroy', [$data->organization->getKey()]), [
            'password' => 'password',
        ]);

        // Assert
        $response->assertForbidden();
    }

    public function test_delete_endpoint_fails_with_not_found_if_id_is_not_uuid(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:delete',
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.organizations.destroy', ['not-uuid']), [
            'password' => 'password',
        ]);

        // Assert
        $response->assertNotFound();
    }

    public function test_delete_endpoint_fails_without_password(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:delete',
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.organizations.destroy', [$data->organization->getKey()]));

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['password']);
        $this->assertDatabaseHas(Organization::class, [
            'id' => $data->organization->getKey(),
        ]);
    }

    public function test_delete_endpoint_fails_with_wrong_password(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:delete',
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.organizations.destroy', [$data->organization->getKey()]), [
            'password' => 'wrong-password',
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['password']);
        $this->assertDatabaseHas(Organization::class, [
            'id' => $data->organization->getKey(),
        ]);
    }

    public function test_delete_endpoint_can_delete_organization(): void
    {
        // Arrange
        $this->mockPrivateStorage();
        $data = $this->createUserWithPermission([
            'organizations:delete',
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.organizations.destroy', [$data->organization->getKey()]), [
            'password' => 'password',
        ]);

        // Assert
        $response->assertNoContent();
        $this->assertDatabaseMissing(Organization::class, [
            'id' => $data->organization->getKey(),
        ]);
    }

    public function test_organization_update_ignores_billable_rate_and_employee_visibility_if_organization_can_not_use_billable_rates(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        $data->organization->billable_rate = 10000;
        $data->organization->employees_can_see_billable_rates = false;
        $data->organization->save();
        $timeEntry = TimeEntry::factory()->forOrganization($data->organization)->forMember($data->member)->create([
            'billable' => true,
            'billable_rate' => 10000,
        ]);
        $this->actAsOrganizationWithoutBillableRates();
        Passport::actingAs($data->user);

        // Act
        $responseRate = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'name' => 'Organization',
            'billable_rate' => 20000,
        ]);
        $responseRemoveRate = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'name' => 'Organization',
            'billable_rate' => null,
        ]);
        $responseVisibility = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'name' => 'Renamed organization',
            'employees_can_see_billable_rates' => true,
        ]);

        // Assert
        $responseRate->assertOk();
        $responseRemoveRate->assertOk();
        $responseVisibility->assertOk();
        $responseVisibility->assertJsonPath('data.employees_can_see_billable_rates', false);
        $data->organization->refresh();
        $this->assertSame('Renamed organization', $data->organization->name);
        $this->assertSame(10000, $data->organization->billable_rate);
        $this->assertFalse($data->organization->employees_can_see_billable_rates);
        $this->assertSame(10000, $timeEntry->refresh()->billable_rate);
    }

    public function test_organization_update_can_remove_employee_visibility_if_organization_can_not_use_billable_rates(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        $data->organization->employees_can_see_billable_rates = true;
        $data->organization->save();
        $this->actAsOrganizationWithoutBillableRates();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'name' => 'Organization',
            'employees_can_see_billable_rates' => false,
        ]);

        // Assert
        $response->assertOk();
        $this->assertFalse($data->organization->refresh()->employees_can_see_billable_rates);
    }

    public function test_organization_exposes_billable_rate_eligibility_for_api_clients(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:view',
        ]);
        $this->actAsOrganizationWithoutBillableRates();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.organizations.show', [$data->organization->getKey()]));

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.can_use_billable_rates', false);
    }

    public function test_delete_endpoint_fails_for_passwordless_user(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:delete',
        ]);
        $data->user->forceFill(['password' => null])->save();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.organizations.destroy', [$data->organization->getKey()]));

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['password']);
        $this->assertDatabaseHas(Organization::class, [
            'id' => $data->organization->getKey(),
        ]);
    }

    public function test_update_endpoint_can_update_the_report_thresholds(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        $this->assertBillableRateServiceIsUnused();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'plan_variance_threshold' => 15,
            'utilization_amber_points' => 5,
        ]);

        // Assert
        $response->assertStatus(200);
        $response->assertJsonPath('data.plan_variance_threshold', 15);
        $response->assertJsonPath('data.utilization_amber_points', 5);
        $organization = $data->organization->refresh();
        $this->assertSame(15, $organization->plan_variance_threshold);
        $this->assertSame(5, $organization->utilization_amber_points);
    }

    public function test_update_endpoint_keeps_the_report_thresholds_if_they_are_not_part_of_the_request(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        $this->assertBillableRateServiceIsUnused();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'name' => 'Renamed',
        ]);

        // Assert
        $response->assertStatus(200);
        $response->assertJsonPath('data.plan_variance_threshold', Organization::DEFAULT_PLAN_VARIANCE_THRESHOLD);
        $response->assertJsonPath('data.utilization_amber_points', Organization::DEFAULT_UTILIZATION_AMBER_POINTS);
    }

    public function test_update_endpoint_fails_if_the_report_thresholds_are_out_of_range(): void
    {
        // Arrange
        $data = $this->createUserWithPermission([
            'organizations:update',
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.organizations.update', [$data->organization->getKey()]), [
            'plan_variance_threshold' => 0,
            'utilization_amber_points' => 101,
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['plan_variance_threshold', 'utilization_amber_points']);
    }
}
