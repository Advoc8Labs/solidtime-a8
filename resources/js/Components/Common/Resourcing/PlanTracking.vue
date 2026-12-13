<script setup lang="ts">
import { computed, ref } from 'vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/packages/ui/src/select';
import StatCard from '@/Components/Common/StatCard.vue';
import { formatCents } from '@/packages/ui/src/utils/money';
import { getOrganizationCurrencyString } from '@/utils/money';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { canPlanResourcing, canViewResourcingCosts } from '@/utils/permissions';
import type { PlanTrackingCompare } from '@/packages/api/src';
import PlanTrackingAttention from './PlanTrackingAttention.vue';
import PlanTrackingChart from './PlanTrackingChart.vue';
import PlanTrackingPeople from './PlanTrackingPeople.vue';
import ShowMoneyToggle from './ShowMoneyToggle.vue';
import {
    COMPARE_OPTIONS,
    STATUS_TONES,
    TONE_DOT_CLASS,
    TONE_TEXT_CLASS,
    compareNotice,
    kpiCards,
    moneyKpiCards,
    splitSentence,
    type PlanFixCall,
} from './planTracking';
import {
    VARIANCE_STATUS_CLASS,
    VARIANCE_STATUS_LABEL,
    formatVariancePercent,
} from './planVsActual';
import { usePlanTrackingFixes, usePlanTrackingQuery } from './usePlanTracking';
import { useProjectPlanQuery } from './useProjectPlan';
import { useShowMoneySetting } from './useShowMoney';

const props = defineProps<{
    projectId: string;
}>();

const emit = defineEmits<{
    /** "Open in plan": switch to the Plan tab with that line highlighted. */
    'open-plan': [allocationId: string];
}>();

const canFix = canPlanResourcing();
const canSeeCosts = canViewResourcingCosts();

const compare = ref<PlanTrackingCompare>('latest');
const { tracking, isLoading, isError, isFetching } = usePlanTrackingQuery(
    () => props.projectId,
    compare
);

// The live plan lines let a "move hours" fix say how many hours it moves. Only needed for planners.
const { plan } = useProjectPlanQuery(() => props.projectId, null, canFix);
const lines = computed(() => plan.value?.lines ?? []);

const { pending, apply } = usePlanTrackingFixes(() => props.projectId);

const { organization } = useOrganizationQuery(getCurrentOrganizationId()!);

const showMoneySetting = useShowMoneySetting();
const money = computed(() => tracking.value?.money ?? null);
const showMoney = computed(() => canSeeCosts && !!money.value && showMoneySetting.value);

const statusTone = computed(() => (tracking.value ? STATUS_TONES[tracking.value.status] : 'grey'));
const sentence = computed(() => splitSentence(tracking.value?.sentence ?? ''));
const notice = computed(() =>
    tracking.value ? compareNotice(tracking.value.compare, tracking.value.compared_to) : null
);
const kpis = computed(() => (tracking.value ? kpiCards(tracking.value.kpis) : []));
// A8: actual to date against planned to date, flagged outside ±threshold % (organization setting)
const variance = computed(() => tracking.value?.variance ?? null);
const moneyKpis = computed(() => (money.value ? moneyKpiCards(money.value) : []));

function formatMoney(cents: number): string {
    return (
        formatCents(
            cents,
            getOrganizationCurrencyString(),
            organization.value?.currency_format,
            organization.value?.currency_symbol,
            organization.value?.number_format
        ) ?? ''
    );
}

/** The Team view URL ("Find someone"), or null where the route is unknown (e.g. in unit tests). */
function teamUrl(query: string): string | null {
    try {
        return route('resourcing') + query;
    } catch {
        return null;
    }
}

function onFix(key: string, call: PlanFixCall) {
    if (call.kind === 'open_plan') {
        emit('open-plan', call.allocationId);
        return;
    }
    if (call.kind === 'find_someone') {
        const href = teamUrl(call.query);
        if (href) window.location.href = href;
        return;
    }
    void apply(key, call);
}
</script>

<template>
    <div class="space-y-4" data-testid="plan_tracking">
        <div v-if="isLoading && !tracking" class="flex justify-center py-10">
            <LoadingSpinner />
        </div>
        <p v-else-if="isError && !tracking" class="py-6 text-sm text-text-secondary">
            Tracking could not be loaded.
        </p>
        <template v-else-if="tracking">
            <!-- 1. Status sentence + compare -->
            <div class="flex flex-wrap items-center gap-3">
                <span
                    class="inline-block size-3 shrink-0 rounded-full"
                    :class="TONE_DOT_CLASS[statusTone]"
                    aria-hidden="true"></span>
                <h2 class="text-xl font-semibold text-text-primary" data-testid="tracking_sentence">
                    <span :class="TONE_TEXT_CLASS[statusTone]">{{ sentence.status }}</span
                    ><template v-if="sentence.rest"> · {{ sentence.rest }}</template>
                </h2>
                <span
                    v-if="variance && variance.status !== 'no_activity'"
                    class="text-xs px-2 py-0.5 rounded-full whitespace-nowrap"
                    :class="VARIANCE_STATUS_CLASS[variance.status]"
                    :title="`Actual to date against planned to date, flagged outside ±${variance.threshold}%`"
                    data-testid="tracking_variance">
                    {{ formatVariancePercent(variance.percent) }}
                    {{ VARIANCE_STATUS_LABEL[variance.status].toLowerCase() }}
                    <template v-if="variance.flagged">
                        · outside ±{{ variance.threshold }}%</template
                    >
                </span>
                <LoadingSpinner v-if="isFetching" class="size-4" />
                <div class="flex-1"></div>
                <ShowMoneyToggle
                    v-if="canSeeCosts && money"
                    v-model="showMoneySetting"
                    test-id="tracking_show_money" />
                <span class="text-xs text-text-secondary">Compare with</span>
                <Select v-model="compare">
                    <SelectTrigger size="sm" class="w-40" aria-label="Compare with">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem
                            v-for="option in COMPARE_OPTIONS"
                            :key="option.value"
                            :value="option.value">
                            {{ option.label }}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </div>
            <p
                v-if="notice"
                class="-mt-2 text-xs text-text-secondary"
                data-testid="tracking_compare_notice">
                {{ notice }}
            </p>
            <p v-else-if="tracking.version" class="-mt-2 text-xs text-text-tertiary">
                Compared with
                {{
                    tracking.version.kind === 'baseline'
                        ? 'the approved baseline'
                        : `change ${tracking.version.number}`
                }}<template v-if="tracking.version.reason"
                    >: {{ tracking.version.reason }}</template
                >
            </p>

            <!-- 2. KPI cards -->
            <dl class="grid grid-cols-2 lg:grid-cols-4 gap-3" data-testid="tracking_kpis">
                <StatCard v-for="card in kpis" :key="card.key" :title="card.title">
                    <span class="tabular-nums">{{ card.value }}</span>
                    <span
                        class="block text-xs font-normal pt-0.5"
                        :class="
                            card.tone === 'grey' ? 'text-text-tertiary' : TONE_TEXT_CLASS[card.tone]
                        "
                        >{{ card.sub }}</span
                    >
                </StatCard>
            </dl>
            <dl
                v-if="showMoney"
                class="grid grid-cols-2 lg:grid-cols-4 gap-3"
                data-testid="tracking_money_kpis">
                <StatCard v-for="card in moneyKpis" :key="card.key" :title="card.title">
                    <span class="tabular-nums">{{ formatMoney(card.cents) }}</span>
                    <span
                        v-if="card.percent !== null"
                        class="ml-1.5 text-sm font-normal text-text-secondary"
                        >{{ card.percent }}%</span
                    >
                    <span
                        v-if="card.sub"
                        class="block text-xs font-normal pt-0.5 text-text-tertiary"
                        >{{ card.sub.label }} {{ formatMoney(card.sub.cents) }}</span
                    >
                </StatCard>
            </dl>

            <!-- 3. Needs attention -->
            <PlanTrackingAttention
                :items="tracking.attention"
                :project-id="projectId"
                :can-fix="canFix"
                :pending="pending"
                :lines="lines"
                :team-url="teamUrl"
                @fix="onFix" />

            <!-- 4. Weekly chart -->
            <PlanTrackingChart
                :weeks="tracking.weeks"
                :current-week="tracking.current_week"
                :has-baseline="tracking.has_baseline" />

            <!-- 5. By person -->
            <PlanTrackingPeople
                :people="tracking.people"
                :attention="tracking.attention"
                :project-id="projectId"
                :can-fix="canFix"
                :pending="pending"
                :show-money="showMoney"
                :format-money="formatMoney"
                @fix="onFix" />
        </template>
    </div>
</template>
