<script setup lang="ts">
import { computed } from 'vue';
import { XMarkIcon } from '@heroicons/vue/20/solid';
import { useStorage } from '@vueuse/core';
import { router } from '@inertiajs/vue3';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { canUpdateOrganization } from '@/utils/permissions';

// A8: a compact card that leaves the navigation room (it took the bottom third of the sidebar), and that
// disappears once breaks are on. No external docs link: the settings page explains the option.
const props = defineProps<{
    breaksEnabled?: boolean;
}>();

const showReleaseInfo = useStorage('showReleaseInfo-breaks', true);
const visible = computed(() => showReleaseInfo.value && props.breaksEnabled === false);

function openOrganizationSettings() {
    router.visit(route('organizations.show', getCurrentOrganizationId()));
}
</script>

<template>
    <div
        v-if="visible"
        class="pb-2 hidden lg:block lg:[@media(max-height:760px)]:hidden"
        data-testid="breaks_release_info">
        <div
            class="flex items-start gap-2 rounded-lg px-2.5 py-1.5 bg-card-background border border-border-secondary text-xs">
            <p class="flex-1 leading-snug">
                <span class="font-semibold text-text-primary">Breaks</span> can now be tracked.
                <button
                    v-if="canUpdateOrganization()"
                    type="button"
                    class="font-medium text-text-primary underline underline-offset-2 hover:text-text-secondary"
                    @click="openOrganizationSettings">
                    Turn on in settings
                </button>
                <template v-else>Ask an admin to turn them on.</template>
            </p>
            <button
                type="button"
                aria-label="Dismiss"
                class="shrink-0 rounded text-text-tertiary hover:text-text-secondary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                @click="showReleaseInfo = false">
                <XMarkIcon class="w-3.5" aria-hidden="true" />
            </button>
        </div>
    </div>
</template>
