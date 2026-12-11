<script setup lang="ts">
import { computed } from 'vue';
import { CheckCircleIcon } from '@heroicons/vue/20/solid';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import Card from '@/Components/Common/Card.vue';
import type { PlanLine, PlanTrackingAttentionItem } from '@/packages/api/src';
import {
    ATTENTION_LABELS,
    ATTENTION_TONES,
    TONE_CHIP_CLASS,
    attentionKey,
    attentionSubject,
    fixLabel,
    planFixCall,
    type PlanFixCall,
} from './planTracking';

const props = defineProps<{
    items: PlanTrackingAttentionItem[];
    projectId: string;
    /** Without `resourcing:plan` the list is read-only: no fix buttons. */
    canFix: boolean;
    /** Keys of items whose fix is running. */
    pending: ReadonlySet<string>;
    /** Live plan lines (when loaded), so a move can say how many hours. */
    lines: PlanLine[];
    /** The Team view URL for a query string, or null where the route is unknown. */
    teamUrl: (query: string) => string | null;
}>();

const emit = defineEmits<{
    fix: [key: string, call: PlanFixCall];
}>();

const rows = computed(() =>
    props.items.map((item) => {
        const call = planFixCall(item, props.projectId);
        const line = item.allocation_id
            ? props.lines.find((candidate) => candidate.id === item.allocation_id)
            : undefined;
        return {
            key: attentionKey(item),
            item,
            call,
            label: fixLabel(item, line),
            href: call?.kind === 'find_someone' ? props.teamUrl(call.query) : null,
        };
    })
);
</script>

<template>
    <Card>
        <div
            class="flex items-center gap-2 px-4 py-3 border-b border-card-background-separator"
            data-testid="tracking_attention">
            <h3 class="text-sm font-semibold text-text-primary">Needs attention</h3>
            <span
                v-if="items.length > 0"
                class="rounded-full bg-secondary px-1.5 text-xs leading-5 text-text-secondary tabular-nums"
                >{{ items.length }}</span
            >
        </div>
        <p
            v-if="items.length === 0"
            class="flex items-center gap-2 px-4 py-4 text-sm text-text-secondary"
            data-testid="tracking_attention_empty">
            <CheckCircleIcon class="w-4 text-green-500" />
            Nothing needs attention.
        </p>
        <ul v-else>
            <li
                v-for="row in rows"
                :key="row.key"
                data-testid="tracking_attention_item"
                class="flex flex-wrap items-center gap-3 px-4 py-2.5 text-sm border-b last:border-b-0 border-card-background-separator">
                <span
                    class="shrink-0 rounded-full px-2 text-xs leading-5"
                    :class="TONE_CHIP_CLASS[ATTENTION_TONES[row.item.type]]"
                    >{{ ATTENTION_LABELS[row.item.type] }}</span
                >
                <span class="flex-1 min-w-[12rem] text-text-secondary">
                    <span class="font-medium text-text-primary">{{
                        attentionSubject(row.item)
                    }}</span>
                    · {{ row.item.detail }}
                </span>
                <template v-if="canFix && row.call">
                    <a
                        v-if="row.call.kind === 'find_someone'"
                        v-show="row.href"
                        :href="row.href ?? undefined"
                        data-testid="tracking_fix"
                        class="inline-flex items-center rounded-lg border border-button-secondary-border bg-button-secondary-background px-2.5 py-1.5 text-xs font-medium text-text-primary shadow-sm hover:bg-button-secondary-background-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        >{{ row.label }}</a
                    >
                    <SecondaryButton
                        v-else
                        size="small"
                        data-testid="tracking_fix"
                        :loading="pending.has(row.key)"
                        @click="emit('fix', row.key, row.call)">
                        {{ row.label }}
                    </SecondaryButton>
                </template>
            </li>
        </ul>
    </Card>
</template>
