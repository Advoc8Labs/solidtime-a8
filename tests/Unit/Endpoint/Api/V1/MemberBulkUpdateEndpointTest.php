<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\EmploymentType;
use App\Enums\Role;
use App\Http\Controllers\Api\V1\MemberController;
use App\Models\Member;
use App\Models\Organization;
use App\Models\User;
use App\Service\BillableRateService;
use App\Service\BillingContract;
use App\Service\MemberSettingsService;
use Laravel\Passport\Passport;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\UsesClass;

#[UsesClass(MemberController::class)]
#[UsesClass(MemberSettingsService::class)]
class MemberBulkUpdateEndpointTest extends ApiEndpointTestAbstract
{
    public function test_bulk_update_is_forbidden_for_managers_and_employees(): void
    {
        foreach ([Role::Manager, Role::Employee] as $role) {
            // Arrange
            $data = $this->createUserWithRole($role);
            Passport::actingAs($data->user);

            // Act
            $response = $this->patchJson(route('api.v1.members.update-multiple', [$data->organization->getKey()]), [
                'members' => [['id' => $data->member->getKey(), 'department' => 'Studio']],
            ]);

            // Assert
            $response->assertForbidden();
            $this->assertNull($data->member->refresh()->department);
        }
    }

    public function test_admin_can_set_the_settings_of_many_members(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $first = Member::factory()->forOrganization($data->organization)->create();
        $second = Member::factory()->forOrganization($data->organization)->create(['department' => 'Old']);
        $this->assertBillableRateServiceIsUnused();
        Passport::actingAs($data->user);

        // Act
        $response = $this->patchJson(route('api.v1.members.update-multiple', [$data->organization->getKey()]), [
            'members' => [
                [
                    'id' => $first->getKey(),
                    'employment_type' => EmploymentType::Freelance->value,
                    'department' => '  Studio  ',
                    'weekly_capacity' => 32 * 3600,
                    'utilization_target' => 75,
                    'cost_rate' => 4500,
                    'timesheet_approver_member_id' => $data->member->getKey(),
                ],
                [
                    'id' => $second->getKey(),
                    'department' => '',
                ],
            ],
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonCount(2, 'data');
        $first->refresh();
        $this->assertSame(EmploymentType::Freelance, $first->employment_type);
        $this->assertSame('Studio', $first->department);
        $this->assertSame(32 * 3600, $first->weekly_capacity);
        $this->assertSame(75, $first->utilization_target);
        $this->assertSame(4500, $first->cost_rate);
        $this->assertSame($data->member->getKey(), $first->timesheet_approver_member_id);
        $second->refresh();
        $this->assertNull($second->department);
    }

    public function test_fields_missing_from_an_item_are_left_as_they_are(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $member = Member::factory()->forOrganization($data->organization)->create([
            'department' => 'Studio',
            'utilization_target' => 80,
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->patchJson(route('api.v1.members.update-multiple', [$data->organization->getKey()]), [
            'members' => [['id' => $member->getKey(), 'utilization_target' => null]],
        ]);

        // Assert
        $response->assertOk();
        $member->refresh();
        $this->assertSame('Studio', $member->department);
        $this->assertNull($member->utilization_target);
    }

    public function test_cost_rate_needs_the_permission_to_view_costs(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['members:bulk-update']);
        $member = Member::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->patchJson(route('api.v1.members.update-multiple', [$data->organization->getKey()]), [
            'members' => [['id' => $member->getKey(), 'department' => 'Studio', 'cost_rate' => 4500]],
        ]);
        $responseWithoutCost = $this->patchJson(route('api.v1.members.update-multiple', [$data->organization->getKey()]), [
            'members' => [['id' => $member->getKey(), 'department' => 'Studio']],
        ]);

        // Assert
        $response->assertForbidden();
        $responseWithoutCost->assertOk();
        $responseWithoutCost->assertJsonMissingPath('data.0.cost_rate');
        $member->refresh();
        $this->assertSame('Studio', $member->department);
        $this->assertNull($member->cost_rate);
    }

    public function test_a_member_cannot_be_their_own_approver(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $member = Member::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->patchJson(route('api.v1.members.update-multiple', [$data->organization->getKey()]), [
            'members' => [['id' => $member->getKey(), 'timesheet_approver_member_id' => $member->getKey()]],
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['members.0.timesheet_approver_member_id']);
        $this->assertNull($member->refresh()->timesheet_approver_member_id);
    }

    public function test_members_and_approvers_of_other_organizations_are_rejected(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $member = Member::factory()->forOrganization($data->organization)->create();
        $otherOrganization = Organization::factory()->create();
        $foreign = Member::factory()->forOrganization($otherOrganization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->patchJson(route('api.v1.members.update-multiple', [$data->organization->getKey()]), [
            'members' => [
                ['id' => $member->getKey(), 'timesheet_approver_member_id' => $foreign->getKey()],
                ['id' => $foreign->getKey(), 'department' => 'Hijacked'],
            ],
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['members.0.timesheet_approver_member_id', 'members.1.id']);
        $this->assertNull($member->refresh()->timesheet_approver_member_id);
        $this->assertNull($foreign->refresh()->department);
    }

    public function test_a_placeholder_cannot_be_an_approver(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $member = Member::factory()->forOrganization($data->organization)->create();
        $placeholder = Member::factory()->forOrganization($data->organization)->forUser(User::factory()->placeholder()->create())->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->patchJson(route('api.v1.members.update-multiple', [$data->organization->getKey()]), [
            'members' => [['id' => $member->getKey(), 'timesheet_approver_member_id' => $placeholder->getKey()]],
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['members.0.timesheet_approver_member_id']);
        $this->assertNull($member->refresh()->timesheet_approver_member_id);
    }

    public function test_an_invalid_item_saves_nothing(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $first = Member::factory()->forOrganization($data->organization)->create();
        $second = Member::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->patchJson(route('api.v1.members.update-multiple', [$data->organization->getKey()]), [
            'members' => [
                ['id' => $first->getKey(), 'department' => 'Studio'],
                ['id' => $second->getKey(), 'utilization_target' => 500],
            ],
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['members.1.utilization_target']);
        $this->assertNull($first->refresh()->department);
    }

    public function test_the_same_member_cannot_be_part_of_the_request_twice(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $member = Member::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->patchJson(route('api.v1.members.update-multiple', [$data->organization->getKey()]), [
            'members' => [
                ['id' => $member->getKey(), 'department' => 'One'],
                ['id' => $member->getKey(), 'department' => 'Two'],
            ],
        ]);

        // Assert
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['members.0.id', 'members.1.id']);
    }

    public function test_a_changed_billable_rate_updates_the_time_entries_of_the_member(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $member = Member::factory()->forOrganization($data->organization)->create(['billable_rate' => 5000]);
        $unchanged = Member::factory()->forOrganization($data->organization)->create(['billable_rate' => 7000]);
        $this->mock(BillableRateService::class, function (MockInterface $mock) use ($member): void {
            $mock->shouldReceive('updateTimeEntriesBillableRateForMember')
                ->once()
                ->withArgs(fn (Member $memberArg): bool => $memberArg->is($member) && $memberArg->billable_rate === 9000);
        });
        Passport::actingAs($data->user);

        // Act
        $response = $this->patchJson(route('api.v1.members.update-multiple', [$data->organization->getKey()]), [
            'members' => [
                ['id' => $member->getKey(), 'billable_rate' => 9000],
                ['id' => $unchanged->getKey(), 'billable_rate' => 7000],
            ],
            'update_existing_time_entries' => true,
        ]);

        // Assert
        $response->assertOk();
        $this->assertSame(9000, $member->refresh()->billable_rate);
    }

    public function test_billable_rate_is_ignored_if_the_organization_cannot_use_billable_rates(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $member = Member::factory()->forOrganization($data->organization)->create(['billable_rate' => 5000]);
        $this->partialMock(BillingContract::class, function (MockInterface $mock): void {
            $mock->shouldReceive('canUseBillableRates')->andReturn(false);
        });
        $this->assertBillableRateServiceIsUnused();
        Passport::actingAs($data->user);

        // Act
        $response = $this->patchJson(route('api.v1.members.update-multiple', [$data->organization->getKey()]), [
            'members' => [['id' => $member->getKey(), 'billable_rate' => 9000, 'department' => 'Studio']],
        ]);

        // Assert
        $response->assertOk();
        $member->refresh();
        $this->assertSame(5000, $member->billable_rate);
        $this->assertSame('Studio', $member->department);
    }

    public function test_single_update_can_set_and_clear_the_approver(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $member = Member::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $responseSet = $this->putJson(route('api.v1.members.update', [$data->organization->getKey(), $member]), [
            'timesheet_approver_member_id' => $data->member->getKey(),
        ]);
        $this->assertSame($data->member->getKey(), $member->refresh()->timesheet_approver_member_id);
        $responseClear = $this->putJson(route('api.v1.members.update', [$data->organization->getKey(), $member]), [
            'timesheet_approver_member_id' => null,
        ]);

        // Assert
        $responseSet->assertOk();
        $responseSet->assertJsonPath('data.timesheet_approver_member_id', $data->member->getKey());
        $responseClear->assertOk();
        $this->assertNull($member->refresh()->timesheet_approver_member_id);
    }

    public function test_single_update_rejects_self_and_foreign_approvers(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Admin);
        $member = Member::factory()->forOrganization($data->organization)->create();
        $foreign = Member::factory()->forOrganization(Organization::factory()->create())->create();
        Passport::actingAs($data->user);

        // Act
        $responseSelf = $this->putJson(route('api.v1.members.update', [$data->organization->getKey(), $member]), [
            'timesheet_approver_member_id' => $member->getKey(),
        ]);
        $responseForeign = $this->putJson(route('api.v1.members.update', [$data->organization->getKey(), $member]), [
            'timesheet_approver_member_id' => $foreign->getKey(),
        ]);

        // Assert
        $responseSelf->assertUnprocessable();
        $responseSelf->assertJsonValidationErrors(['timesheet_approver_member_id']);
        $responseForeign->assertUnprocessable();
        $responseForeign->assertJsonValidationErrors(['timesheet_approver_member_id']);
        $this->assertNull($member->refresh()->timesheet_approver_member_id);
    }
}
