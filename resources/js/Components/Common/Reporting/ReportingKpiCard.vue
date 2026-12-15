<script setup lang="ts">
/**
 * A8: a key figure of a report page (like StatCard) with an optional InfoTip that defines it.
 */
import InfoTip from '@/packages/ui/src/tooltip/InfoTip.vue';

defineProps<{
    title: string;
    /** Definition of the figure, shown in an InfoTip next to the title. */
    info?: string | null;
}>();
</script>

<template>
    <div class="rounded-lg bg-card-background border-card-border shadow-card border px-3.5 py-2.5">
        <dt class="flex items-center gap-1 font-medium text-sm text-text-secondary">
            {{ title }}
            <InfoTip v-if="info" :label="title" :text="info" />
        </dt>
        <dd class="text-xl text-text-primary pt-1 font-medium">
            <slot>--</slot>
        </dd>
    </div>
</template>
