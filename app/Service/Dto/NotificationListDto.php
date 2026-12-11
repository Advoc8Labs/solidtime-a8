<?php

declare(strict_types=1);

namespace App\Service\Dto;

use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;

/**
 * The latest notifications of the current user in one organization
 */
readonly class NotificationListDto
{
    /**
     * @param  Collection<int, DatabaseNotification>  $notifications  Newest first
     */
    public function __construct(
        public Collection $notifications,
        public int $unreadCount,
    ) {}
}
