<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { BellIcon } from '@heroicons/vue/20/solid';
import { Popover, PopoverContent, PopoverTrigger } from '@/packages/ui/src/popover';
import { Button } from '@/packages/ui/src/Buttons';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import type { AppNotification } from '@/packages/api/src';
import { useAppNotifications } from '@/utils/useAppNotifications';
import Hint from '@/packages/ui/src/tooltip/Hint.vue';

const dayjs = getDayJsInstance();
const { notifications, unreadCount, markRead } = useAppNotifications();

function open(notification: AppNotification) {
    if (notification.read_at === null) {
        markRead.mutate([notification.id]);
    }
    router.visit(notification.path);
}

function timeAgo(createdAt: string | null): string {
    return createdAt ? dayjs(createdAt).fromNow() : '';
}
</script>

<template>
    <Popover>
        <!-- A8: an icon-only button gets a tooltip. The hint sits inside the trigger: wrapped around
             it, the popover would anchor to the tooltip and open off-screen. -->
        <PopoverTrigger as-child>
            <Button
                variant="ghost"
                size="icon"
                class="relative h-7 w-7 flex-shrink-0"
                data-testid="notification_bell"
                :aria-label="
                    unreadCount > 0 ? `${unreadCount} unread notifications` : 'Notifications'
                ">
                <Hint text="Notifications">
                    <BellIcon class="h-4 w-4 text-icon-default" />
                </Hint>
                <span
                    v-if="unreadCount > 0"
                    data-testid="notification_bell_count"
                    class="absolute -top-0.5 -right-0.5 min-w-[15px] h-[15px] rounded-full bg-red-500 px-1 text-[10px] font-semibold leading-[15px] text-white">
                    {{ unreadCount > 9 ? '9+' : unreadCount }}
                </span>
            </Button>
        </PopoverTrigger>
        <PopoverContent class="w-80 p-0" align="start">
            <div
                class="flex items-center justify-between px-4 py-2.5 border-b border-default-background-separator">
                <span class="text-sm font-semibold text-text-primary">Notifications</span>
                <button
                    v-if="unreadCount > 0"
                    type="button"
                    class="text-xs text-text-secondary hover:text-text-primary"
                    @click="markRead.mutate(undefined)">
                    Mark all as read
                </button>
            </div>
            <div class="max-h-96 overflow-y-auto">
                <p
                    v-if="notifications.length === 0"
                    class="px-4 py-6 text-center text-sm text-text-tertiary">
                    You're all caught up.
                </p>
                <button
                    v-for="notification in notifications"
                    :key="notification.id"
                    type="button"
                    data-testid="notification_item"
                    class="flex w-full gap-3 px-4 py-2.5 text-left hover:bg-tertiary border-b border-default-background-separator last:border-b-0"
                    @click="open(notification)">
                    <span
                        class="mt-1.5 h-2 w-2 shrink-0 rounded-full"
                        :class="
                            notification.read_at === null ? 'bg-accent-400' : 'bg-transparent'
                        " />
                    <span class="min-w-0 flex-1">
                        <span class="block text-sm font-medium text-text-primary">{{
                            notification.title
                        }}</span>
                        <span class="block text-xs text-text-secondary line-clamp-2">{{
                            notification.body
                        }}</span>
                        <span class="block text-[11px] text-text-tertiary mt-0.5">{{
                            timeAgo(notification.created_at)
                        }}</span>
                    </span>
                </button>
            </div>
        </PopoverContent>
    </Popover>
</template>
