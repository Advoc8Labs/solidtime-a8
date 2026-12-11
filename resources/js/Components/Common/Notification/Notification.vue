<template>
    <!-- Global notification live region, render this permanently at the end of the document -->
    <!-- Notification panel, dynamically insert this into the live region when it needs to be displayed -->
    <transition
        enter-active-class="transform ease-out duration-300 transition"
        enter-from-class="translate-y-2 opacity-0 sm:translate-y-0 sm:translate-x-2"
        enter-to-class="translate-y-0 opacity-100 sm:translate-x-0"
        leave-active-class="transition ease-in duration-100"
        leave-from-class="opacity-100"
        leave-to-class="opacity-0">
        <div
            v-if="show"
            class="pointer-events-auto w-full max-w-sm overflow-hidden rounded-lg border border-card-border bg-card-background shadow-lg ring-1 ring-black text-text-primary ring-opacity-5">
            <div class="p-4">
                <div class="flex items-start">
                    <div class="flex-shrink-0">
                        <CheckCircleIcon
                            v-if="type === 'success'"
                            class="h-6 w-6 text-green-400"
                            aria-hidden="true" />
                        <XCircleIcon
                            v-if="type === 'error'"
                            class="h-6 w-6 text-red-400"
                            aria-hidden="true" />
                    </div>
                    <div class="ml-3 w-0 flex-1 pt-0.5">
                        <p class="text-sm font-medium text-text-primary">
                            {{ title }}
                        </p>
                        <p v-if="message" class="mt-1 text-sm text-text-secondary">
                            {{ message }}
                        </p>
                        <button
                            v-if="action"
                            type="button"
                            class="mt-1 text-sm font-semibold text-accent-400 hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-ring rounded"
                            @click="runAction">
                            {{ action.label }}
                        </button>
                    </div>
                    <div class="ml-4 flex flex-shrink-0">
                        <button
                            type="button"
                            class="inline-flex rounded-md bg-card-background text-text-secondary hover:text-text-primary focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                            @click="show = false">
                            <span class="sr-only">Close</span>
                            <XMarkIcon class="h-5 w-5" aria-hidden="true" />
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </transition>
</template>

<script setup lang="ts">
import { ref } from 'vue';
import { CheckCircleIcon, XCircleIcon } from '@heroicons/vue/24/outline';
import { XMarkIcon } from '@heroicons/vue/20/solid';
import type { NotificationAction, NotificationType } from '@/utils/notification';

const props = defineProps<{
    title: string;
    type: NotificationType;
    message?: string;
    action?: NotificationAction;
}>();

const emit = defineEmits<{ action: [] }>();

const show = ref(true);

function runAction() {
    props.action?.onClick();
    show.value = false;
    emit('action');
}
</script>
