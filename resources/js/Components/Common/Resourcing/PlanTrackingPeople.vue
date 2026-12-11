<script setup lang="ts">
import { computed } from 'vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import Card from '@/Components/Common/Card.vue';
import type { PlanTrackingAttentionItem, PlanTrackingPerson } from '@/packages/api/src';
import {
    STATUS_LABELS,
    STATUS_TONES,
    TONE_CHIP_CLASS,
    VARIANCE_TONE_CLASS,
    attentionKey,
    formatSignedHours,
    formatTrackingHours,
    personRows,
    planFixCall,
    type PlanFixCall,
} from './planTracking';

const props = defineProps<{
    people: PlanTrackingPerson[];
    attention: PlanTrackingAttentionItem[];
    projectId: string;
    canFix: boolean;
    pending: ReadonlySet<string>;
    showMoney: boolean;
    formatMoney: (cents: number) => string;
}>();

const emit = defineEmits<{
    fix: [key: string, call: PlanFixCall];
}>();

const rows = computed(() =>
    personRows(props.people, props.attention).map((row) => ({
        ...row,
        addCall: row.addFix ? planFixCall(row.addFix, props.projectId) : null,
        addKey: row.addFix ? attentionKey(row.addFix) : '',
    }))
);

function money(cents: number | undefined): string {
    return cents === undefined ? '–' : props.formatMoney(cents);
}
</script>

<template>
    <Card>
        <div class="px-4 py-3 border-b border-card-background-separator">
            <h3 class="text-sm font-semibold text-text-primary">By person</h3>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm" data-testid="tracking_people">
                <thead>
                    <tr class="text-xs text-text-secondary">
                        <th scope="col" class="px-4 py-2 text-left font-medium">Person</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium">Planned total</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium">
                            Planned to date
                        </th>
                        <th scope="col" class="px-3 py-2 text-right font-medium">Actual to date</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium">Variance</th>
                        <template v-if="showMoney">
                            <th scope="col" class="px-3 py-2 text-right font-medium">
                                Bill (plan)
                            </th>
                            <th scope="col" class="px-3 py-2 text-right font-medium">
                                Bill to date
                            </th>
                            <th scope="col" class="px-3 py-2 text-right font-medium">
                                Cost to date
                            </th>
                        </template>
                        <th scope="col" class="px-4 py-2 text-left font-medium">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="rows.length === 0">
                        <td
                            :colspan="showMoney ? 9 : 6"
                            class="px-4 py-4 text-sm text-text-secondary">
                            Nobody is on the plan or has logged time yet.
                        </td>
                    </tr>
                    <tr
                        v-for="row in rows"
                        :key="row.key"
                        data-testid="tracking_person"
                        class="border-t border-card-background-separator tabular-nums"
                        :class="row.isUnplanned ? 'bg-amber-500/5' : ''">
                        <th scope="row" class="px-4 py-2 text-left font-medium text-text-primary">
                            {{ row.label }}
                            <span
                                v-if="row.isUnplanned"
                                class="ml-1 text-xs font-normal text-amber-500"
                                >· not on plan</span
                            >
                            <span
                                v-else-if="!row.person.member_id"
                                class="ml-1 text-xs font-normal text-text-tertiary"
                                >· no one yet</span
                            >
                        </th>
                        <td class="px-3 py-2 text-right">
                            {{
                                row.isUnplanned
                                    ? '–'
                                    : formatTrackingHours(row.person.planned_total)
                            }}
                        </td>
                        <td class="px-3 py-2 text-right">
                            {{
                                row.isUnplanned
                                    ? '–'
                                    : formatTrackingHours(row.person.planned_to_date)
                            }}
                        </td>
                        <td class="px-3 py-2 text-right">
                            {{ formatTrackingHours(row.person.actual_to_date) }}
                        </td>
                        <td
                            class="px-3 py-2 text-right"
                            data-testid="tracking_person_variance"
                            :class="VARIANCE_TONE_CLASS[row.varianceTone]">
                            {{ formatSignedHours(row.person.variance) }}
                        </td>
                        <template v-if="showMoney">
                            <td class="px-3 py-2 text-right">
                                {{ money(row.person.planned_billable) }}
                            </td>
                            <td class="px-3 py-2 text-right">
                                {{ money(row.person.actual_billable) }}
                            </td>
                            <td class="px-3 py-2 text-right">
                                {{ money(row.person.actual_cost) }}
                            </td>
                        </template>
                        <td class="px-4 py-2">
                            <div class="flex items-center gap-2">
                                <span
                                    class="rounded-full px-2 text-xs leading-5 whitespace-nowrap"
                                    :class="TONE_CHIP_CLASS[STATUS_TONES[row.person.status]]"
                                    >{{ STATUS_LABELS[row.person.status] }}</span
                                >
                                <SecondaryButton
                                    v-if="canFix && row.addCall"
                                    size="small"
                                    data-testid="tracking_person_add"
                                    :loading="pending.has(row.addKey)"
                                    @click="emit('fix', row.addKey, row.addCall)">
                                    Add to plan
                                </SecondaryButton>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </Card>
</template>
