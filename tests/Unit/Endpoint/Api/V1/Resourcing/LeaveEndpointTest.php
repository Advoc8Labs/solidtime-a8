<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1\Resourcing;

use App\Enums\LeaveKind;
use App\Http\Controllers\Api\V1\Resourcing\MemberLeaveController;
use App\Models\Member;
use App\Models\MemberLeave;
use App\Service\BillingContract;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Unit\Endpoint\Api\V1\ApiEndpointTestAbstract;

#[UsesClass(MemberLeaveController::class)]
class LeaveEndpointTest extends ApiEndpointTestAbstract
{
    /**
     * @return array<string, string|null>
     */
    private function leaveBody(): array
    {
        return [
            'starts_on' => '2027-01-04',
            'ends_on' => '2027-01-08',
            'kind' => LeaveKind::Holiday->value,
            'note' => 'Skiing',
        ];
    }

    // Index

    public function test_index_endpoint_returns_the_own_leaves_without_any_permission_ordered_by_start_descending(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        $older = MemberLeave::factory()->forMember($data->member)->between(Carbon::parse('2027-01-04'), Carbon::parse('2027-01-05'))->create();
        $newer = MemberLeave::factory()->forMember($data->member)->between(Carbon::parse('2027-03-01'), Carbon::parse('2027-03-02'))->create();
        $otherMember = Member::factory()->forOrganization($data->organization)->create();
        MemberLeave::factory()->forMember($otherMember)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing-people.leaves.index', [$data->organization->getKey(), $data->member->getKey()]));

        // Assert
        $response->assertOk();
        $this->assertSame([$newer->getKey(), $older->getKey()], collect($response->json('data'))->pluck('id')->all());
        $response->assertJsonPath('data.0.member_id', $data->member->getKey());
        $response->assertJsonPath('data.0.starts_on', '2027-03-01');
        $response->assertJsonPath('data.0.ends_on', '2027-03-02');
        $response->assertJsonPath('data.0.kind', $newer->kind->value);
    }

    public function test_index_endpoint_fails_for_the_leaves_of_another_member_without_the_members_update_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['members:view']);
        $otherMember = Member::factory()->forOrganization($data->organization)->create();
        MemberLeave::factory()->forMember($otherMember)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing-people.leaves.index', [$data->organization->getKey(), $otherMember->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_index_endpoint_returns_the_leaves_of_another_member_with_the_members_update_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['members:update']);
        $otherMember = Member::factory()->forOrganization($data->organization)->create();
        $leave = MemberLeave::factory()->forMember($otherMember)->create();
        MemberLeave::factory()->forMember($data->member)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing-people.leaves.index', [$data->organization->getKey(), $otherMember->getKey()]));

        // Assert
        $response->assertOk();
        $this->assertSame([$leave->getKey()], collect($response->json('data'))->pluck('id')->all());
    }

    public function test_index_endpoint_fails_if_the_member_belongs_to_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['members:update']);
        $otherData = $this->createUserWithPermission(['members:update']);
        MemberLeave::factory()->forMember($otherData->member)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing-people.leaves.index', [$data->organization->getKey(), $otherData->member->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_index_endpoint_fails_for_the_own_membership_of_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['members:update']);
        $otherData = $this->createUserWithPermission(['members:update']);
        // The user is also a member of the other organization, but the URL names the first organization
        $ownMemberInOtherOrganization = Member::factory()->forUser($data->user)->forOrganization($otherData->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.resourcing-people.leaves.index', [$data->organization->getKey(), $ownMemberInOtherOrganization->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    // Store

    public function test_store_endpoint_creates_an_own_leave_without_any_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing-people.leaves.store', [$data->organization->getKey(), $data->member->getKey()]), $this->leaveBody());

        // Assert
        $response->assertCreated();
        $response->assertJsonPath('data.member_id', $data->member->getKey());
        $response->assertJsonPath('data.starts_on', '2027-01-04');
        $response->assertJsonPath('data.ends_on', '2027-01-08');
        $response->assertJsonPath('data.kind', 'holiday');
        $response->assertJsonPath('data.note', 'Skiing');
        $leave = MemberLeave::query()->findOrFail($response->json('data.id'));
        $this->assertSame($data->organization->getKey(), $leave->organization_id);
        $this->assertSame($data->member->getKey(), $leave->member_id);
        $this->assertSame('2027-01-04', $leave->starts_on->toDateString());
        $this->assertSame('2027-01-08', $leave->ends_on->toDateString());
        $this->assertSame(LeaveKind::Holiday, $leave->kind);
    }

    public function test_store_endpoint_creates_a_leave_for_another_member_with_the_members_update_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['members:update']);
        $otherMember = Member::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing-people.leaves.store', [$data->organization->getKey(), $otherMember->getKey()]), [
            'starts_on' => '2027-01-04',
            'ends_on' => '2027-01-04',
            'kind' => LeaveKind::Sick->value,
        ]);

        // Assert
        $response->assertCreated();
        $response->assertJsonPath('data.member_id', $otherMember->getKey());
        $response->assertJsonPath('data.note', null);
        $this->assertSame(1, MemberLeave::query()->whereBelongsTo($otherMember, 'member')->count());
    }

    public function test_store_endpoint_fails_for_another_member_without_the_members_update_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['members:view']);
        $otherMember = Member::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing-people.leaves.store', [$data->organization->getKey(), $otherMember->getKey()]), $this->leaveBody());

        // Assert
        $response->assertForbidden();
        $this->assertSame(0, MemberLeave::query()->count());
    }

    public function test_store_endpoint_fails_if_the_member_belongs_to_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['members:update']);
        $otherData = $this->createUserWithPermission(['members:update']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing-people.leaves.store', [$data->organization->getKey(), $otherData->member->getKey()]), $this->leaveBody());

        // Assert
        $response->assertForbidden();
        $this->assertSame(0, MemberLeave::query()->count());
    }

    public function test_store_endpoint_fails_if_the_organization_is_blocked(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['members:update']);
        $this->partialMock(BillingContract::class, function (MockInterface $mock): void {
            $mock->shouldReceive('isBlocked')->andReturn(true);
        });
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing-people.leaves.store', [$data->organization->getKey(), $data->member->getKey()]), $this->leaveBody());

        // Assert
        $response->assertStatus(400);
        $this->assertSame(0, MemberLeave::query()->count());
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<int, string>}>
     */
    public static function invalidStoreBodyProvider(): array
    {
        return [
            'missing fields' => [[], ['starts_on', 'ends_on', 'kind']],
            'ends before it starts' => [['starts_on' => '2027-01-08', 'ends_on' => '2027-01-07', 'kind' => 'holiday'], ['ends_on']],
            'invalid date format' => [['starts_on' => '04.01.2027', 'ends_on' => '2027-01-07', 'kind' => 'holiday'], ['starts_on']],
            'unknown kind' => [['starts_on' => '2027-01-04', 'ends_on' => '2027-01-07', 'kind' => 'vacation'], ['kind']],
            'note too long' => [['starts_on' => '2027-01-04', 'ends_on' => '2027-01-07', 'kind' => 'other', 'note' => str_repeat('a', 501)], ['note']],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<int, string>  $errorKeys
     */
    #[DataProvider('invalidStoreBodyProvider')]
    public function test_store_endpoint_fails_with_invalid_data(array $body, array $errorKeys): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['members:update']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.resourcing-people.leaves.store', [$data->organization->getKey(), $data->member->getKey()]), $body);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors($errorKeys);
        $this->assertSame(0, MemberLeave::query()->count());
    }

    // Update

    public function test_update_endpoint_updates_an_own_leave_without_any_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        $leave = MemberLeave::factory()->forMember($data->member)->between(Carbon::parse('2027-01-04'), Carbon::parse('2027-01-08'))->create([
            'kind' => LeaveKind::Holiday->value,
            'note' => 'Skiing',
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing-people.leaves.update', [$data->organization->getKey(), $leave->getKey()]), [
            'starts_on' => '2027-01-05',
            'ends_on' => '2027-01-12',
            'kind' => LeaveKind::Other->value,
            'note' => null,
        ]);

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.starts_on', '2027-01-05');
        $response->assertJsonPath('data.ends_on', '2027-01-12');
        $leave->refresh();
        $this->assertSame('2027-01-05', $leave->starts_on->toDateString());
        $this->assertSame('2027-01-12', $leave->ends_on->toDateString());
        $this->assertSame(LeaveKind::Other, $leave->kind);
        $this->assertNull($leave->note);
    }

    public function test_update_endpoint_only_changes_the_fields_of_the_request(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        $leave = MemberLeave::factory()->forMember($data->member)->between(Carbon::parse('2027-01-04'), Carbon::parse('2027-01-08'))->create([
            'kind' => LeaveKind::Holiday->value,
            'note' => 'Skiing',
        ]);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing-people.leaves.update', [$data->organization->getKey(), $leave->getKey()]), [
            'ends_on' => '2027-01-09',
        ]);

        // Assert
        $response->assertOk();
        $leave->refresh();
        $this->assertSame('2027-01-04', $leave->starts_on->toDateString());
        $this->assertSame('2027-01-09', $leave->ends_on->toDateString());
        $this->assertSame(LeaveKind::Holiday, $leave->kind);
        $this->assertSame('Skiing', $leave->note);
    }

    public function test_update_endpoint_fails_for_the_leave_of_another_member_without_the_members_update_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['members:view']);
        $otherMember = Member::factory()->forOrganization($data->organization)->create();
        $leave = MemberLeave::factory()->forMember($otherMember)->create(['note' => 'Before']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing-people.leaves.update', [$data->organization->getKey(), $leave->getKey()]), [
            'note' => 'After',
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame('Before', $leave->refresh()->note);
    }

    public function test_update_endpoint_updates_the_leave_of_another_member_with_the_members_update_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['members:update']);
        $otherMember = Member::factory()->forOrganization($data->organization)->create();
        $leave = MemberLeave::factory()->forMember($otherMember)->create(['note' => 'Before']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing-people.leaves.update', [$data->organization->getKey(), $leave->getKey()]), [
            'note' => 'After',
        ]);

        // Assert
        $response->assertOk();
        $this->assertSame('After', $leave->refresh()->note);
    }

    public function test_update_endpoint_fails_if_the_leave_belongs_to_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['members:update']);
        $otherData = $this->createUserWithPermission(['members:update']);
        $leave = MemberLeave::factory()->forMember($otherData->member)->create(['note' => 'Before']);
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing-people.leaves.update', [$data->organization->getKey(), $leave->getKey()]), [
            'note' => 'After',
        ]);

        // Assert
        $response->assertForbidden();
        $this->assertSame('Before', $leave->refresh()->note);
    }

    public function test_update_endpoint_fails_if_only_the_end_is_sent_and_it_is_before_the_stored_start(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        $leave = MemberLeave::factory()->forMember($data->member)->between(Carbon::parse('2027-01-04'), Carbon::parse('2027-01-08'))->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing-people.leaves.update', [$data->organization->getKey(), $leave->getKey()]), [
            'ends_on' => '2027-01-03',
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['ends_on']);
        $this->assertSame('2027-01-08', $leave->refresh()->ends_on->toDateString());
    }

    public function test_update_endpoint_fails_if_only_the_start_is_sent_and_it_is_after_the_stored_end(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        $leave = MemberLeave::factory()->forMember($data->member)->between(Carbon::parse('2027-01-04'), Carbon::parse('2027-01-08'))->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing-people.leaves.update', [$data->organization->getKey(), $leave->getKey()]), [
            'starts_on' => '2027-01-09',
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['starts_on']);
        $this->assertSame('2027-01-04', $leave->refresh()->starts_on->toDateString());
    }

    public function test_update_endpoint_fails_with_an_unknown_kind_or_a_too_long_note(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        $leave = MemberLeave::factory()->forMember($data->member)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->putJson(route('api.v1.resourcing-people.leaves.update', [$data->organization->getKey(), $leave->getKey()]), [
            'kind' => 'vacation',
            'note' => str_repeat('a', 501),
        ]);

        // Assert
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['kind', 'note']);
    }

    // Destroy

    public function test_destroy_endpoint_deletes_an_own_leave_without_any_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        $leave = MemberLeave::factory()->forMember($data->member)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.resourcing-people.leaves.destroy', [$data->organization->getKey(), $leave->getKey()]));

        // Assert
        $response->assertNoContent();
        $this->assertDatabaseMissing(MemberLeave::class, ['id' => $leave->getKey()]);
    }

    public function test_destroy_endpoint_fails_for_the_leave_of_another_member_without_the_members_update_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['members:view']);
        $otherMember = Member::factory()->forOrganization($data->organization)->create();
        $leave = MemberLeave::factory()->forMember($otherMember)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.resourcing-people.leaves.destroy', [$data->organization->getKey(), $leave->getKey()]));

        // Assert
        $response->assertForbidden();
        $this->assertDatabaseHas(MemberLeave::class, ['id' => $leave->getKey()]);
    }

    public function test_destroy_endpoint_deletes_the_leave_of_another_member_with_the_members_update_permission(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['members:update']);
        $otherMember = Member::factory()->forOrganization($data->organization)->create();
        $leave = MemberLeave::factory()->forMember($otherMember)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.resourcing-people.leaves.destroy', [$data->organization->getKey(), $leave->getKey()]));

        // Assert
        $response->assertNoContent();
        $this->assertDatabaseMissing(MemberLeave::class, ['id' => $leave->getKey()]);
    }

    public function test_destroy_endpoint_fails_if_the_leave_belongs_to_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission(['members:update']);
        $otherData = $this->createUserWithPermission(['members:update']);
        $leave = MemberLeave::factory()->forMember($otherData->member)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.resourcing-people.leaves.destroy', [$data->organization->getKey(), $leave->getKey()]));

        // Assert
        $response->assertForbidden();
        $this->assertDatabaseHas(MemberLeave::class, ['id' => $leave->getKey()]);
    }

    public function test_destroy_endpoint_fails_for_the_own_leave_in_another_organization(): void
    {
        // Arrange
        $data = $this->createUserWithPermission();
        $otherData = $this->createUserWithPermission();
        $ownMemberInOtherOrganization = Member::factory()->forUser($data->user)->forOrganization($otherData->organization)->create();
        $leave = MemberLeave::factory()->forMember($ownMemberInOtherOrganization)->create();
        Passport::actingAs($data->user);

        // Act
        $response = $this->deleteJson(route('api.v1.resourcing-people.leaves.destroy', [$data->organization->getKey(), $leave->getKey()]));

        // Assert
        $response->assertForbidden();
        $this->assertDatabaseHas(MemberLeave::class, ['id' => $leave->getKey()]);
    }
}
