<script setup lang="ts">
import { computed } from 'vue';
import type { PlanDiff } from '@/packages/api/src';
import { formatDiffRow, formatHoursLabel, formatSignedHours, sortDiffRows } from './planVersions';

const props = defineProps<{
    diff: PlanDiff;
    /** Bill amount delta to show in the total row; null hides it. */
    billableDelta?: number | null;
    formatSignedMoney?: (cents: number) => string;
}>();

const rows = computed(() => sortDiffRows(props.diff.lines.map((line) => formatDiffRow(line))));

const summary = computed(() => {
    const parts: string[] = [];
    if (props.diff.added_count) parts.push(`${props.diff.added_count} added`);
    if (props.diff.changed_count) parts.push(`${props.diff.changed_count} changed`);
    if (props.diff.removed_count) parts.push(`${props.diff.removed_count} removed`);
    return parts.join(' · ');
});

const changeClass: Record<string, string> = {
    added: 'bg-green-500/15 text-green-500',
    removed: 'bg-red-500/15 text-red-400',
    changed: 'bg-secondary text-text-secondary',
};
</script>

<template>
    <div class="rounded-lg border border-card-border text-sm" data-testid="plan_diff_list">
        <ul class="divide-y divide-card-background-separator">
            <li
                v-for="row in rows"
                :key="row.id"
                class="flex items-start justify-between gap-3 px-3 py-2"
                :data-change="row.change"
                data-testid="plan_diff_row">
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-medium text-text-primary truncate">{{ row.name }}</span>
                        <span
                            class="rounded-full px-2 py-0.5 text-[11px] font-medium"
                            :class="changeClass[row.change]"
                            >{{ row.changeLabel }}</span
                        >
                    </div>
                    <div class="text-xs text-text-tertiary tabular-nums">
                        {{ row.hours }}<template v-if="row.weeks"> · {{ row.weeks }}</template>
                    </div>
                </div>
                <span
                    class="shrink-0 font-semibold tabular-nums"
                    :class="row.deltaSign === 0 ? 'text-text-tertiary' : 'text-text-primary'"
                    >{{ row.delta }}</span
                >
            </li>
        </ul>
        <div
            class="flex items-center justify-between gap-3 rounded-b-lg border-t border-card-border bg-card-background px-3 py-2 font-semibold text-text-primary">
            <span>
                Total
                <span class="ml-1 text-xs font-normal text-text-tertiary">{{ summary }}</span>
            </span>
            <span class="tabular-nums" data-testid="plan_diff_total">
                {{ formatHoursLabel(diff.total_seconds_before) }} →
                {{ formatHoursLabel(diff.total_seconds_after) }} ·
                {{ formatSignedHours(diff.total_seconds_delta) }}
                <template
                    v-if="
                        billableDelta !== null && billableDelta !== undefined && formatSignedMoney
                    ">
                    · {{ formatSignedMoney(billableDelta) }}
                </template>
            </span>
        </div>
    </div>
</template>
