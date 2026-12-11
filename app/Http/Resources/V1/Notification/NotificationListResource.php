<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Notification;

use App\Http\Resources\V1\BaseResource;
use App\Service\Dto\NotificationListDto;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/**
 * @property NotificationListDto $resource
 */
class NotificationListResource extends BaseResource
{
    public function __construct(NotificationListDto $resource)
    {
        parent::__construct($resource);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $notifications = [];
        foreach ($this->resource->notifications as $notification) {
            $notifications[] = $this->notification($notification);
        }

        return [
            /** The latest notifications, newest first */
            'notifications' => $notifications,
            /** Number of unread notifications in the organization */
            'unread_count' => $this->resource->unreadCount,
        ];
    }

    /**
     * @return array{id: string, kind: string, title: string, body: string, path: string, read_at: string|null, created_at: string|null}
     */
    private function notification(DatabaseNotification $notification): array
    {
        /** @var array<string, mixed> $data */
        $data = $notification->data;

        return [
            'id' => (string) $notification->id,
            'kind' => (string) ($data['kind'] ?? ''),
            'title' => (string) ($data['title'] ?? ''),
            'body' => (string) ($data['body'] ?? ''),
            'path' => (string) ($data['path'] ?? '/'),
            'read_at' => $notification->read_at?->toIso8601ZuluString(),
            'created_at' => $notification->created_at?->toIso8601ZuluString(),
        ];
    }
}
