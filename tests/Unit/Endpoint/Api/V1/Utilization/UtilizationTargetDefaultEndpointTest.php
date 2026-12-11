<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1\Utilization;

use App\Enums\EmploymentType;
use App\Enums\Role;
use App\Enums\UtilizationTargetKind;
use App\Http\Controllers\Api\V1\Utilization\UtilizationTargetDefaultController;
use App\Models\Organization;
use App\Models\UtilizationTargetDefault;
use App\Service\BillingContract;
use Laravel\Passport\Passport;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Unit\Endpoint\Api\V1\ApiEndpointTestAbstract;

#[UsesClass(UtilizationTargetDefaultController::class)]
class UtilizationTargetDefaultEndpointTest extends ApiEndpointTestAbstract
{
    // Index

    public function test_index_endpoint_returns_the_defaults_of_the_organization_ordered_by_kind_and_value(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:view']);
        $designer = UtilizationTargetDefault::factory()->forOrganization($data->organization)->forJobTitle('designer', 80)->create();
        $art = UtilizationTargetDefault::factory()->forOrganization($data->organization)->forJobTitle('Art Director', 60)->create();
        $studio = UtilizationTargetDefault::factory()->forOrganization($data->organization)->forDepartment('Studio', 75)->create();
        $freelance = UtilizationTargetDefault::factory()->forOrganization($data->organization)->forEmploymentType(EmploymentType::Freelance, 90)->create();
        UtilizationTargetDefault::factory()->forOrganization(Organization::factory()->create())->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.utilization-target-defaults.index', [$data->organization->getKey()]));

        // Assert
        $response->assertOk();
        $this->assertSame(
            [$studio->getKey(), $freelance->getKey(), $art->getKey(), $designer->getKey()],
            collect($response->json('data'))->pluck('id')->all()
        );
        $response->assertJsonPath('data.0.kind', 'department');
        $response->assertJsonPath('data.0.value', 'Studio');
        $response->assertJsonPath('data.0.target', 75);
        $response->assertJsonPath('data.1.kind', 'employment_type');
        $response->assertJsonPath('data.1.value', 'freelance');
        $response->assertJsonPath('data.2.kind', 'job_title');
    }

    public function test_index_endpoint_is_allowed_for_employees(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        UtilizationTargetDefault::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.utilization-target-defaults.index', [$data->organization->getKey()]));

        // Assert
        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
    }

    public function test_index_endpoint_fails_without_the_organizations_view_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.utilization-target-defaults.index', [$data->organization->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_index_endpoint_fails_if_user_is_not_a_member_of_the_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:view']);
        $otherOrganization = Organization::factory()->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.utilization-target-defaults.index', [$otherOrganization->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    // Store

    public function test_store_endpoint_creates_a_default_with_the_organizations_update_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.utilization-target-defaults.store', [$data->organization->getKey()]), [
            'kind' => 'job_title',
            'value' => '  Senior Designer ',
            'target' => 80,
        ]);

        // Assert
        $response->assertCreated();
        $response->assertJsonPath('data.kind', 'job_title');
        $response->assertJsonPath('data.value', 'Senior Designer');
        $response->assertJsonPath('data.target', 80);
        $default = UtilizationTargetDefault::query()->findOrFail($response->json('data.id'));
        $this->assertSame($data->organization->getKey(), $default->organization_id);
        $this->assertSame(UtilizationTargetKind::JobTitle, $default->kind);
        $this->assertSame('Senior Designer', $default->value);
        $this->assertSame(80, $default->target);
    }

    public function test_store_endpoint_stores_employment_types_in_lower_case(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.utilization-target-defaults.store', [$data->organization->getKey()]), [
            'kind' => 'employment_type',
            'value' => 'FTE',
            'target' => 85,
        ]);

        // Assert
        $response->assertCreated();
        $response->assertJsonPath('data.value', 'fte');
    }

    public function test_store_endpoint_accepts_targets_of_0_and_200(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        Passport::actingAs($data->user);

        // Act
        $responseZero = $this->postJson(route('api.v1.utilization-target-defaults.store', [$data->organization->getKey()]), [
            'kind' => 'department',
            'value' => 'Operations',
            'target' => 0,
        ]);
        $responseMax = $this->postJson(route('api.v1.utilization-target-defaults.store', [$data->organization->getKey()]), [
            'kind' => 'department',
            'value' => 'Studio',
            'target' => 200,
        ]);

        // Assert
        $responseZero->assertCreated();
        $responseZero->assertJsonPath('data.target', 0);
        $responseMax->assertCreated();
        $responseMax->assertJsonPath('data.target', 200);
    }

    public function test_store_endpoint_fails_for_employees(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.utilization-target-defaults.store', [$data->organization->getKey()]), [
            'kind' => 'department',
            'value' => 'Studio',
            'target' => 80,
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame(0, UtilizationTargetDefault::query()->count());
    }

    public function test_store_endpoint_fails_with_422_if_the_value_exists_for_the_kind_ignoring_case(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        UtilizationTargetDefault::factory()->forOrganization($data->organization)->forJobTitle('Designer', 80)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.utilization-target-defaults.store', [$data->organization->getKey()]), [
            'kind' => 'job_title',
            'value' => ' DESIGNER ',
            'target' => 70,
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['value']);
        $this->assertSame(1, UtilizationTargetDefault::query()->whereBelongsTo($data->organization, 'organization')->count());
    }

    public function test_store_endpoint_allows_the_same_value_for_another_kind_or_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        UtilizationTargetDefault::factory()->forOrganization($data->organization)->forJobTitle('Design', 80)->create();
        UtilizationTargetDefault::factory()->forOrganization(Organization::factory()->create())->forDepartment('Design', 80)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.utilization-target-defaults.store', [$data->organization->getKey()]), [
            'kind' => 'department',
            'value' => 'Design',
            'target' => 70,
        ]);

        // Assert
        $response->assertCreated();
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    public static function invalidStoreBodyProvider(): array
    {
        return [
            'missing fields' => [[], ['kind', 'value', 'target']],
            'unknown kind' => [['kind' => 'role', 'value' => 'Designer', 'target' => 80], ['kind']],
            'value too long' => [['kind' => 'job_title', 'value' => str_repeat('a', 256), 'target' => 80], ['value']],
            'value only whitespace' => [['kind' => 'job_title', 'value' => '   ', 'target' => 80], ['value']],
            'invalid employment type' => [['kind' => 'employment_type', 'value' => 'contractor', 'target' => 80], ['value']],
            'negative target' => [['kind' => 'department', 'value' => 'Studio', 'target' => -1], ['target']],
            'target over 200' => [['kind' => 'department', 'value' => 'Studio', 'target' => 201], ['target']],
            'target not an integer' => [['kind' => 'department', 'value' => 'Studio', 'target' => 80.5], ['target']],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  list<string>  $errorKeys
     */
    #[DataProvider('invalidStoreBodyProvider')]
    public function test_store_endpoint_fails_with_invalid_data(array $body, array $errorKeys): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.utilization-target-defaults.store', [$data->organization->getKey()]), $body);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors($errorKeys);
        $this->assertSame(0, UtilizationTargetDefault::query()->count());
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
        $response = $this->postJson(route('api.v1.utilization-target-defaults.store', [$data->organization->getKey()]), [
            'kind' => 'department',
            'value' => 'Studio',
            'target' => 80,
        ]);

        // Assert
        $response->assertStatus(400);
        $this->assertSame(0, UtilizationTargetDefault::query()->count());
    }

    // Update

    public function test_update_endpoint_updates_a_default_with_the_organizations_update_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        $default = UtilizationTargetDefault::factory()->forOrganization($data->organization)->forJobTitle('Designer', 80)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.utilization-target-defaults.update', [$data->organization->getKey(), $default->getKey()]), [
            'kind' => 'department',
            'value' => ' Creative ',
            'target' => 65,
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.id', $default->getKey());
        $response->assertJsonPath('data.kind', 'department');
        $response->assertJsonPath('data.value', 'Creative');
        $response->assertJsonPath('data.target', 65);
        $default->refresh();
        $this->assertSame(UtilizationTargetKind::Department, $default->kind);
        $this->assertSame('Creative', $default->value);
        $this->assertSame(65, $default->target);
    }

    public function test_update_endpoint_keeps_fields_that_are_not_part_of_the_request(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        $default = UtilizationTargetDefault::factory()->forOrganization($data->organization)->forJobTitle('Designer', 80)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.utilization-target-defaults.update', [$data->organization->getKey(), $default->getKey()]), [
            'target' => 90,
        ]);

        // Assert
        $response->assertOk();
        $default->refresh();
        $this->assertSame(UtilizationTargetKind::JobTitle, $default->kind);
        $this->assertSame('Designer', $default->value);
        $this->assertSame(90, $default->target);
    }

    public function test_update_endpoint_can_change_the_case_of_its_own_value(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        $default = UtilizationTargetDefault::factory()->forOrganization($data->organization)->forJobTitle('designer', 80)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.utilization-target-defaults.update', [$data->organization->getKey(), $default->getKey()]), [
            'value' => 'Designer',
        ]);

        // Assert
        $response->assertOk();
        $this->assertSame('Designer', $default->refresh()->value);
    }

    public function test_update_endpoint_fails_with_422_if_another_default_has_the_value_ignoring_case(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        UtilizationTargetDefault::factory()->forOrganization($data->organization)->forJobTitle('Designer', 80)->create();
        $default = UtilizationTargetDefault::factory()->forOrganization($data->organization)->forJobTitle('Editor', 70)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.utilization-target-defaults.update', [$data->organization->getKey(), $default->getKey()]), [
            'value' => 'designer',
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['value']);
        $this->assertSame('Editor', $default->refresh()->value);
    }

    public function test_update_endpoint_checks_the_stored_value_against_a_new_kind(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        $default = UtilizationTargetDefault::factory()->forOrganization($data->organization)->forJobTitle('Designer', 80)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.utilization-target-defaults.update', [$data->organization->getKey(), $default->getKey()]), [
            'kind' => 'employment_type',
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['value']);
        $this->assertSame(UtilizationTargetKind::JobTitle, $default->refresh()->kind);
    }

    public function test_update_endpoint_fails_with_invalid_target(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        $default = UtilizationTargetDefault::factory()->forOrganization($data->organization)->create(['target' => 80]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.utilization-target-defaults.update', [$data->organization->getKey(), $default->getKey()]), [
            'target' => 201,
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['target']);
        $this->assertSame(80, $default->refresh()->target);
    }

    public function test_update_endpoint_fails_for_employees(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $default = UtilizationTargetDefault::factory()->forOrganization($data->organization)->create(['target' => 80]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.utilization-target-defaults.update', [$data->organization->getKey(), $default->getKey()]), [
            'target' => 50,
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame(80, $default->refresh()->target);
    }

    public function test_update_endpoint_fails_if_the_default_belongs_to_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        $otherData = $this->createUserWithPermission(['organizations:update']);
        $default = UtilizationTargetDefault::factory()->forOrganization($otherData->organization)->create(['target' => 80]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.utilization-target-defaults.update', [$data->organization->getKey(), $default->getKey()]), [
            'target' => 50,
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame(80, $default->refresh()->target);
    }

    // Destroy

    public function test_destroy_endpoint_deletes_a_default_with_the_organizations_update_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        $default = UtilizationTargetDefault::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.utilization-target-defaults.destroy', [$data->organization->getKey(), $default->getKey()]));

        // Assert
        $response->assertNoContent();
        $this->assertDatabaseMissing(UtilizationTargetDefault::class, ['id' => $default->getKey()]);
    }

    public function test_destroy_endpoint_fails_for_employees(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $default = UtilizationTargetDefault::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.utilization-target-defaults.destroy', [$data->organization->getKey(), $default->getKey()]));

        // Assert
        $response->assertForbidden();
        $this->assertDatabaseHas(UtilizationTargetDefault::class, ['id' => $default->getKey()]);
    }

    public function test_destroy_endpoint_fails_if_the_default_belongs_to_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['organizations:update']);
        $otherData = $this->createUserWithPermission(['organizations:update']);
        $default = UtilizationTargetDefault::factory()->forOrganization($otherData->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.utilization-target-defaults.destroy', [$data->organization->getKey(), $default->getKey()]));

        // Assert
        $response->assertForbidden();
        $this->assertDatabaseHas(UtilizationTargetDefault::class, ['id' => $default->getKey()]);
    }
}
