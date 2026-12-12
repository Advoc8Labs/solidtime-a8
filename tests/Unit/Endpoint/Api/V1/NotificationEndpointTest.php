<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\Timesheet\TimesheetApprovalReminderNotification;
use App\Notifications\Timesheet\TimesheetSubmittedNotification;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\UsesClass;

#[UsesClass(NotificationController::class)]
class NotificationEndpointTest extends ApiEndpointTestAbstract
{
    private function storeNotification(User $user, Organization $organization, bool $read = false): string
    {
        $notification = new TimesheetApprovalReminderNotification($organization->getKey(), 3, 2);
        $id = (string) Str::uuid();
        $user->notifications()->create([
            'id' => $id,
            'type' => $notification::class,
            'data' => $notification->toArray($user),
            'read_at' => $read ? now() : null,
        ]);

        return $id;
    }

    public function test_index_returns_only_my_notifications_of_this_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $otherOrganization = Organization::factory()->create();
        $mine = $this->storeNotification($data->user, $data->organization);
        $this->storeNotification($data->user, $data->organization, read: true);
        $this->storeNotification($data->user, $otherOrganization);
        $this->storeNotification($data->owner, $data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->getJson(route('api.v1.notifications.index', [$data->organization->getKey()]));

        // Assert
        $response->assertOk();
        $response->assertJsonPath('data.unread_count', 1);
        $response->assertJsonCount(2, 'data.notifications');
        $response->assertJsonFragment([
            'id' => $mine,
            'kind' => 'timesheet_approval_reminder',
            'path' => '/approvals',
            'read_at' => null,
        ]);
    }

    public function test_index_fails_for_users_outside_the_organization(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $outsider = User::factory()->create();
        Passport::actingAs($outsider);

        // Act
        $response = $this->getJson(route('api.v1.notifications.index', [$data->organization->getKey()]));

        // Assert
        $response->assertForbidden();
    }

    public function test_mark_read_marks_the_given_notifications(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $first = $this->storeNotification($data->user, $data->organization);
        $second = $this->storeNotification($data->user, $data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.notifications.read', [$data->organization->getKey()]), [
            'ids' => [$first],
        ]);

        // Assert
        $response->assertNoContent();
        $this->assertNotNull($data->user->notifications()->find($first)?->read_at);
        $this->assertNull($data->user->notifications()->find($second)?->read_at);
    }

    public function test_mark_read_without_ids_marks_all_of_this_organization_only(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $otherOrganization = Organization::factory()->create();
        $here = $this->storeNotification($data->user, $data->organization);
        $elsewhere = $this->storeNotification($data->user, $otherOrganization);
        $someoneElses = $this->storeNotification($data->owner, $data->organization);
        Passport::actingAs($data->user);

        // Act
        $response = $this->postJson(route('api.v1.notifications.read', [$data->organization->getKey()]));

        // Assert
        $response->assertNoContent();
        $this->assertNotNull($data->user->notifications()->find($here)?->read_at);
        $this->assertNull($data->user->notifications()->find($elsewhere)?->read_at);
        $this->assertNull($data->owner->notifications()->find($someoneElses)?->read_at);
    }

    public function test_submitted_notification_mail_links_to_the_approvals_page(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Manager);
        $notification = new TimesheetSubmittedNotification($data->organization->getKey(), 'Jo Bloggs', ['2026-12-14', '2026-12-15'], 27000);

        // Act
        $mail = $notification->toMail($data->user);

        // Assert
        $this->assertSame(['database', 'mail'], $notification->via($data->user));
        $this->assertStringContainsString('Jo Bloggs', (string) $mail->subject);
        $this->assertStringEndsWith('/approvals', (string) $mail->actionUrl);
    }
}
