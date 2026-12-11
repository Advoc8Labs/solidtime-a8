<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\V1\Notification\NotificationReadRequest;
use App\Http\Resources\V1\Notification\NotificationListResource;
use App\Models\Organization;
use App\Service\Dto\NotificationListDto;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;

/**
 * The notification bell: notifications of the current user in one organization
 */
class NotificationController extends Controller
{
    /**
     * Number of notifications returned
     */
    private const int LIMIT = 30;

    /**
     * Get my notifications
     *
     * The latest notifications of the current user in the organization, newest first, and the number of unread ones.
     *
     * @throws AuthorizationException
     *
     * @operationId getMyNotifications
     */
    public function index(Organization $organization): NotificationListResource
    {
        $this->checkPermission($organization, 'organizations:view');
        $user = $this->user();

        $notifications = $user->notifications()
            ->whereJsonContains('data', ['organization_id' => $organization->getKey()])
            ->latest()
            ->limit(self::LIMIT)
            ->get();
        $unread = $user->unreadNotifications()
            ->whereJsonContains('data', ['organization_id' => $organization->getKey()])
            ->count();

        return new NotificationListResource(new NotificationListDto($notifications->values(), $unread));
    }

    /**
     * Mark my notifications as read
     *
     * Marks the given notifications of the current user as read, or all of them in the organization when no IDs are given.
     *
     * @throws AuthorizationException
     *
     * @operationId markMyNotificationsRead
     */
    public function markRead(Organization $organization, NotificationReadRequest $request): JsonResponse
    {
        $this->checkPermission($organization, 'organizations:view');
        $ids = $request->getIds();

        $this->user()->unreadNotifications()
            ->whereJsonContains('data', ['organization_id' => $organization->getKey()])
            ->when($ids !== null, fn ($query) => $query->whereIn('id', $ids))
            ->update(['read_at' => now()]);

        return response()->json(null, 204);
    }
}
