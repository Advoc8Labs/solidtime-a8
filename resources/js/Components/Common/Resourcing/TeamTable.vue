<script setup lang="ts">
import { computed, ref } from 'vue';
import { Popover, PopoverContent, PopoverTrigger } from '@/packages/ui/src/popover';
import { Button } from '@/packages/ui/src/Buttons';
import Hint from '@/packages/ui/src/tooltip/Hint.vue';
import type { TeamPerson, TeamWeek } from '@/packages/api/src';
import {
    bucketClasses,
    cellLabel,
    formatHours,
    freeHours,
    hasTimeOff,
    loadBucket,
    rowState,
    weekLabel,
} from '@/Components/Common/Resourcing/teamView';
import { employmentTypeOptions } from '@/Components/Common/Resourcing/memberResourcingForm';
import { twMerge } from 'tailwind-merge';
import {
    type FlagChip,
    flagChip,
    flagChipClasses,
} from '@/Components/Common/Resourcing/utilizationFlags';

const props = defineProps<{
    people: TeamPerson[];
    weeks: string[];
    searchActive: boolean;
    canPlan: boolean;
    loading: boolean;
    /** Active current-month utilization flags per member ID (only with utilization:view:all) */
    utilizationFlags?: Record<string, string[]>;
    /** Amber band of the organization in points, for the "under target" hint */
    amberPoints?: number;
}>();

const TENTATIVE_HINT = 'Tentative bookings, not counted in the load %.';

function cellHint(week: TeamWeek): string {
    const label = cellLabel(week);
    return label.tentative ? `${label.title} · ${TENTATIVE_HINT}` : label.title;
}

const emit = defineEmits<{
    book: [person: TeamPerson, monday: string, freeHours: number];
}>();

const openCell = ref<string | null>(null);

const flagChips = computed(() => {
    const chips: Record<string, FlagChip> = {};
    for (const [memberId, flags] of Object.entries(props.utilizationFlags ?? {})) {
        const chip = flagChip(flags, props.amberPoints);
        if (chip) {
            chips[memberId] = chip;
        }
    }
    return chips;
});

function cellKey(person: TeamPerson, monday: string): string {
    return `${person.member_id}:${monday}`;
}

function setOpen(person: TeamPerson, monday: string, open: boolean) {
    const key = cellKey(person, monday);
    if (open) {
        openCell.value = key;
    } else if (openCell.value === key) {
        openCell.value = null;
    }
}

function weekOf(person: TeamPerson, monday: string): TeamWeek {
    return (
        person.weeks[monday] ?? {
            capacity_seconds: 0,
            firm_seconds: 0,
            tentative_seconds: 0,
            unplanned_actual_seconds: 0,
            leave_days: 0,
            holiday_days: 0,
            projects: [],
        }
    );
}

function typeLabel(person: TeamPerson): string {
    return (
        employmentTypeOptions.find((option) => option.value === person.employment_type)?.label ??
        person.employment_type
    );
}

function book(person: TeamPerson, monday: string) {
    openCell.value = null;
    emit('book', person, monday, freeHours(weekOf(person, monday)));
}
</script>

<template>
    <div class="overflow-x-auto rounded-lg border border-card-border bg-card-background">
        <table
            class="w-full text-sm border-separate border-spacing-0"
            data-testid="resourcing_team_table">
            <thead>
                <tr>
                    <th
                        scope="col"
                        class="sticky left-0 z-10 bg-card-background text-left font-medium text-text-secondary px-4 py-2 border-b border-card-background-separator min-w-56">
                        Person
                    </th>
                    <th
                        v-for="monday in props.weeks"
                        :key="monday"
                        scope="col"
                        class="font-medium text-text-secondary px-1 py-2 border-b border-card-background-separator min-w-20 text-center">
                        {{ weekLabel(monday) }}
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-if="!props.loading && props.people.length === 0">
                    <td
                        :colspan="props.weeks.length + 1"
                        class="px-4 py-8 text-center text-text-tertiary">
                        No people match these filters.
                    </td>
                </tr>
                <tr
                    v-for="person in props.people"
                    :key="person.member_id"
                    :data-state="rowState(person, props.searchActive)"
                    :class="{
                        'opacity-45': rowState(person, props.searchActive) === 'dimmed',
                    }">
                    <th
                        scope="row"
                        :class="
                            twMerge(
                                'sticky left-0 z-10 bg-card-background text-left font-medium px-4 py-2 border-b border-card-background-separator',
                                rowState(person, props.searchActive) === 'match' &&
                                    'bg-accent-50 dark:bg-accent-300/10 shadow-[inset_3px_0_0] shadow-accent-500'
                            )
                        ">
                        <div class="flex items-center gap-2">
                            <span class="text-text-primary truncate">{{ person.name }}</span>
                            <span
                                class="text-xs px-1.5 py-0.5 rounded-full bg-secondary text-text-secondary whitespace-nowrap"
                                >{{ typeLabel(person) }}</span
                            >
                            <span
                                v-if="person.is_placeholder"
                                class="text-xs px-1.5 py-0.5 rounded-full border border-card-border text-text-tertiary whitespace-nowrap"
                                >placeholder</span
                            >
                            <Hint
                                v-if="flagChips[person.member_id]"
                                :text="flagChips[person.member_id]!.title"
                                focusable>
                                <span
                                    :class="
                                        twMerge(
                                            'text-xs px-1.5 py-0.5 rounded-full whitespace-nowrap',
                                            flagChipClasses(flagChips[person.member_id]!.tone)
                                        )
                                    "
                                    data-testid="team_utilization_flag"
                                    >{{ flagChips[person.member_id]!.label }}</span
                                >
                            </Hint>
                        </div>
                        <div class="text-xs font-normal text-text-tertiary truncate">
                            {{ [person.job_title, person.department].filter(Boolean).join(' · ') }}
                            <span
                                v-if="rowState(person, props.searchActive) === 'match'"
                                class="text-text-secondary"
                                >{{ person.job_title || person.department ? ' · ' : '' }}match</span
                            >
                        </div>
                    </th>
                    <td
                        v-for="monday in props.weeks"
                        :key="monday"
                        class="p-0.5 border-b border-card-background-separator">
                        <Popover
                            :open="openCell === cellKey(person, monday)"
                            @update:open="(open: boolean) => setOpen(person, monday, open)">
                            <!-- The hint sits inside the trigger: wrapped around it, the popover would anchor to the tooltip -->
                            <PopoverTrigger as-child>
                                <button
                                    type="button"
                                    :aria-label="`${person.name}, week of ${weekLabel(monday)}: ${cellHint(weekOf(person, monday))}`"
                                    :data-bucket="loadBucket(weekOf(person, monday))"
                                    :class="
                                        twMerge(
                                            'w-full h-11 rounded flex flex-col items-center justify-center leading-tight tabular-nums focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                                            bucketClasses[loadBucket(weekOf(person, monday))],
                                            hasTimeOff(weekOf(person, monday)) &&
                                                'resourcing-hatched'
                                        )
                                    ">
                                    <Hint :text="cellHint(weekOf(person, monday))">
                                        <span
                                            class="flex flex-col items-center justify-center w-full h-full">
                                            <span>{{
                                                cellLabel(weekOf(person, monday)).main
                                            }}</span>
                                            <span
                                                v-if="cellLabel(weekOf(person, monday)).tentative"
                                                class="text-[10.5px] text-purple-600 dark:text-purple-300"
                                                >{{
                                                    cellLabel(weekOf(person, monday)).tentative
                                                }}</span
                                            >
                                        </span>
                                    </Hint>
                                </button>
                            </PopoverTrigger>
                            <PopoverContent class="w-72 p-3 space-y-2 text-sm" align="start">
                                <div class="font-semibold text-text-primary">
                                    {{ person.name }} · week of {{ weekLabel(monday) }}
                                </div>
                                <div class="text-xs text-text-secondary">
                                    {{ formatHours(weekOf(person, monday).firm_seconds) }} firm of
                                    {{ formatHours(weekOf(person, monday).capacity_seconds) }}
                                    <template v-if="weekOf(person, monday).leave_days > 0">
                                        · {{ weekOf(person, monday).leave_days }} days leave
                                    </template>
                                    <template v-if="weekOf(person, monday).holiday_days > 0">
                                        · {{ weekOf(person, monday).holiday_days }} holidays
                                    </template>
                                </div>
                                <ul class="space-y-1">
                                    <li
                                        v-for="project in weekOf(person, monday).projects"
                                        :key="project.project_id"
                                        class="flex items-center justify-between gap-2">
                                        <a
                                            :href="
                                                route('projects.show', {
                                                    project: project.project_id,
                                                })
                                            "
                                            class="flex items-center gap-2 min-w-0 hover:underline">
                                            <span
                                                class="inline-block size-2.5 rounded-full shrink-0"
                                                :style="{ backgroundColor: project.color }"></span>
                                            <span class="truncate">{{ project.project_name }}</span>
                                            <Hint
                                                v-if="project.is_tentative"
                                                :text="TENTATIVE_HINT">
                                                <span
                                                    class="text-[10.5px] text-purple-600 dark:text-purple-300"
                                                    >tent.</span
                                                >
                                            </Hint>
                                        </a>
                                        <span class="tabular-nums text-text-secondary">{{
                                            formatHours(project.seconds)
                                        }}</span>
                                    </li>
                                    <li
                                        v-if="weekOf(person, monday).unplanned_actual_seconds > 0"
                                        class="flex items-center justify-between gap-2 text-text-tertiary">
                                        <span>Tracked without a plan</span>
                                        <span class="tabular-nums">{{
                                            formatHours(
                                                weekOf(person, monday).unplanned_actual_seconds
                                            )
                                        }}</span>
                                    </li>
                                    <li
                                        v-if="
                                            weekOf(person, monday).projects.length === 0 &&
                                            weekOf(person, monday).unplanned_actual_seconds === 0
                                        "
                                        class="text-text-tertiary">
                                        Nothing planned this week.
                                    </li>
                                </ul>
                                <div
                                    v-if="props.canPlan"
                                    class="pt-2 border-t border-card-background-separator">
                                    <Button size="sm" @click="book(person, monday)">
                                        Book onto project…
                                    </Button>
                                </div>
                            </PopoverContent>
                        </Popover>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>

<style scoped>
.resourcing-hatched {
    background-image: repeating-linear-gradient(
        135deg,
        transparent 0,
        transparent 4px,
        rgb(127 127 127 / 0.18) 4px,
        rgb(127 127 127 / 0.18) 6px
    );
}
</style>
