<?php

declare(strict_types=1);

namespace Tests\Unit\Filament\Resources;

use App\Enums\EmploymentType;
use App\Enums\Role;
use App\Filament\Resources\MemberSettingsResource;
use App\Filament\Resources\MemberSettingsResource\Pages\ListMemberSettings;
use App\Models\Member;
use App\Models\Organization;
use App\Models\User;
use App\Service\MemberSettingsService;
use Illuminate\Support\Facades\Config;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Unit\Filament\FilamentTestCase;

#[UsesClass(MemberSettingsResource::class)]
#[UsesClass(MemberSettingsService::class)]
class MemberSettingsResourceTest extends FilamentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Config::set('auth.super_admins', ['admin@example.com']);
        $user = User::factory()->withPersonalOrganization()->create([
            'email' => 'admin@example.com',
        ]);

        $this->actingAs($user);
    }

    public function test_lists_members_and_hides_placeholders_by_default(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $members = Member::factory()->forOrganization($organization)->count(2)->create();
        $placeholder = Member::factory()->forOrganization($organization)->role(Role::Placeholder)->create();

        // Act
        $response = Livewire::test(ListMemberSettings::class);

        // Assert
        $response->assertSuccessful();
        $response->assertCanSeeTableRecords($members);
        $response->assertCanNotSeeTableRecords([$placeholder]);
    }

    public function test_missing_settings_filter_shows_only_members_with_empty_settings(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $approver = Member::factory()->forOrganization($organization)->create();
        $complete = Member::factory()->forOrganization($organization)->create([
            'department' => 'Studio',
            'weekly_capacity' => 40 * 3600,
            'utilization_target' => 80,
            'billable_rate' => 15000,
            'cost_rate' => 6000,
            'timesheet_approver_member_id' => $approver->getKey(),
        ]);
        $empty = Member::factory()->forOrganization($organization)->create();

        // Act
        $response = Livewire::test(ListMemberSettings::class)
            ->filterTable('missing_settings');

        // Assert
        $response->assertCanSeeTableRecords([$empty]);
        $response->assertCanNotSeeTableRecords([$complete]);
    }

    public function test_inline_edit_saves_hours_and_money_in_storage_units(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $member = Member::factory()->forOrganization($organization)->create();

        // Act
        $response = Livewire::test(ListMemberSettings::class);
        $response->call('updateTableColumnState', 'weekly_capacity', $member->getKey(), '32.5');
        $response->call('updateTableColumnState', 'cost_rate', $member->getKey(), '45.50');
        $response->call('updateTableColumnState', 'department', $member->getKey(), ' Studio ');

        // Assert
        $member->refresh();
        $this->assertSame(117000, $member->weekly_capacity);
        $this->assertSame(4550, $member->cost_rate);
        $this->assertSame('Studio', $member->department);
    }

    public function test_bulk_action_sets_filled_fields_and_skips_approver_of_other_organizations(): void
    {
        // Arrange
        $organization = Organization::factory()->create();
        $approver = Member::factory()->forOrganization($organization)->create();
        $first = Member::factory()->forOrganization($organization)->create(['department' => 'Keep']);
        $second = Member::factory()->forOrganization($organization)->create();
        $foreign = Member::factory()->forOrganization(Organization::factory()->create())->create();

        // Act
        $response = Livewire::test(ListMemberSettings::class)
            ->callTableBulkAction('set_fields', [$first, $second, $foreign, $approver], data: [
                'employment_type' => EmploymentType::Freelance->value,
                'department' => null,
                'weekly_capacity' => '30',
                'utilization_target' => '70',
                'timesheet_approver_member_id' => $approver->getKey(),
            ]);

        // Assert
        $response->assertHasNoTableBulkActionErrors();
        $first->refresh();
        $this->assertSame(EmploymentType::Freelance, $first->employment_type);
        $this->assertSame('Keep', $first->department);
        $this->assertSame(30 * 3600, $first->weekly_capacity);
        $this->assertSame(70, $first->utilization_target);
        $this->assertSame($approver->getKey(), $first->timesheet_approver_member_id);
        $this->assertSame($approver->getKey(), $second->refresh()->timesheet_approver_member_id);
        $foreign->refresh();
        $this->assertNull($foreign->timesheet_approver_member_id);
        $this->assertSame(70, $foreign->utilization_target);
        $this->assertNull($approver->refresh()->timesheet_approver_member_id);
    }

    public function test_non_super_admins_cannot_open_the_page(): void
    {
        // Arrange
        $user = User::factory()->withPersonalOrganization()->create(['email' => 'someone@example.com']);
        $this->actingAs($user);

        // Act
        $response = $this->get(MemberSettingsResource::getUrl('index'));

        // Assert
        $response->assertForbidden();
    }
}
