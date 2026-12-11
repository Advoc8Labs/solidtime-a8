<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogTitle,
} from 'reka-ui';
import { ClockIcon, XMarkIcon } from '@heroicons/vue/20/solid';
import { Dialog } from '@/packages/ui/src/dialog';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import type { ClientSignoff, PlanVersion } from '@/packages/api/src';
import { canApproveResourcing, canViewAllResourcing } from '@/utils/permissions';
import PlanDiffList from './PlanDiffList.vue';
import { SIGNOFF_OPTIONS, formatHoursLabel, signoffLabel, versionTitle } from './planVersions';
import {
    usePlanVersionActions,
    usePlanVersionQuery,
    usePlanVersionsQuery,
} from './usePlanVersions';

const props = defineProps<{
    projectId: string;
    showMoney: boolean;
    formatMoney: (cents: number) => string;
}>();

const dayjs = getDayJsInstance();
const canApprove = canApproveResourcing();
// The versions endpoints need `resourcing:view:all`; employees only see their own line.
const canView = canViewAllResourcing();

const open = ref(false);
const selectedId = ref<string | null>(null);

const { versions, isLoading, isError } = usePlanVersionsQuery(
    () => props.projectId,
    () => open.value && canView
);
const { version: detail, isFetching: detailLoading } = usePlanVersionQuery(
    () => props.projectId,
    () => (open.value ? selectedId.value : null)
);
const { updateSignoff } = usePlanVersionActions(() => props.projectId);

// Select the newest version when the panel opens (or once the list arrives).
watch([open, versions], ([isOpen, list]) => {
    if (!isOpen) return;
    if (!selectedId.value || !list.some((v) => v.id === selectedId.value)) {
        selectedId.value = list[0]?.id ?? null;
    }
});

const latest = computed(() => versions.value[0] ?? null);

function money(cents: number | null | undefined): string | null {
    if (!props.showMoney || cents === null || cents === undefined) return null;
    return props.formatMoney(cents);
}

function createdLabel(version: PlanVersion): string {
    const date = version.created_at ? dayjs(version.created_at).format('MMM D, YYYY') : '';
    return [date, version.created_by_name].filter(Boolean).join(' · ');
}

const signoffClass: Record<ClientSignoff, string> = {
    not_needed: 'bg-secondary text-text-secondary',
    pending: 'bg-amber-500/15 text-amber-500',
    approved: 'bg-green-500/15 text-green-500',
};

const savingSignoff = ref<string | null>(null);

async function onSignoffChange(version: PlanVersion, event: Event) {
    const value = (event.target as HTMLSelectElement).value as ClientSignoff;
    if (value === version.client_signoff) return;
    savingSignoff.value = version.id;
    try {
        await updateSignoff(version, value);
    } catch {
        (event.target as HTMLSelectElement).value = version.client_signoff;
    } finally {
        savingSignoff.value = null;
    }
}
</script>

<template>
    <template v-if="canView">
        <SecondaryButton :icon="ClockIcon" data-testid="plan_history_button" @click="open = true">
            History
        </SecondaryButton>
        <Dialog v-model:open="open">
            <DialogPortal>
                <DialogOverlay
                    class="fixed inset-0 z-50 bg-default-background/30 backdrop-blur-sm" />
                <DialogContent
                    class="fixed inset-y-0 right-0 z-50 flex w-full max-w-md flex-col border-l border-border-tertiary bg-default-background shadow-lg outline-none"
                    data-testid="plan_history_panel">
                    <div class="flex items-start justify-between gap-3 px-5 pt-5 pb-3">
                        <div>
                            <DialogTitle class="text-base font-semibold text-text-primary"
                                >Plan history</DialogTitle
                            >
                            <DialogDescription class="mt-1 text-xs text-text-secondary">
                                <template v-if="latest">
                                    Latest: v{{ latest.number }} ·
                                    {{ formatHoursLabel(latest.total_seconds) }}
                                    <template v-if="money(latest.total_billable)">
                                        · {{ money(latest.total_billable) }}
                                    </template>
                                </template>
                                <template v-else>Approved versions of this plan.</template>
                            </DialogDescription>
                        </div>
                        <DialogClose
                            class="rounded p-1 text-text-secondary hover:text-text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            aria-label="Close">
                            <XMarkIcon class="w-5" />
                        </DialogClose>
                    </div>

                    <div class="flex-1 overflow-y-auto px-5 pb-5">
                        <div v-if="isLoading" class="flex justify-center py-8">
                            <LoadingSpinner />
                        </div>
                        <p v-else-if="isError" class="py-4 text-sm text-text-secondary">
                            The history could not be loaded.
                        </p>
                        <p
                            v-else-if="versions.length === 0"
                            class="py-4 text-sm text-text-secondary">
                            No versions yet. Approving the plan saves the baseline.
                        </p>
                        <ul v-else class="divide-y divide-card-background-separator">
                            <li
                                v-for="version in versions"
                                :key="version.id"
                                class="py-3"
                                data-testid="plan_history_version">
                                <div
                                    role="button"
                                    tabindex="0"
                                    class="rounded-md -mx-2 px-2 py-1 cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                    :class="
                                        selectedId === version.id
                                            ? 'bg-card-background'
                                            : 'hover:bg-card-background'
                                    "
                                    :aria-pressed="selectedId === version.id"
                                    @click="selectedId = version.id"
                                    @keydown.enter.prevent="selectedId = version.id"
                                    @keydown.space.prevent="selectedId = version.id">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-sm font-semibold text-text-primary">{{
                                            versionTitle(version)
                                        }}</span>
                                        <select
                                            v-if="canApprove && version.kind === 'change'"
                                            :value="version.client_signoff"
                                            :disabled="savingSignoff === version.id"
                                            class="rounded-md border-input-border bg-input-background py-0.5 pl-2 pr-7 text-xs text-text-primary"
                                            aria-label="Client sign-off"
                                            data-testid="plan_history_signoff"
                                            @click.stop
                                            @keydown.stop
                                            @change="onSignoffChange(version, $event)">
                                            <option
                                                v-for="option in SIGNOFF_OPTIONS"
                                                :key="option.value"
                                                :value="option.value">
                                                Sign-off: {{ option.label }}
                                            </option>
                                        </select>
                                        <span
                                            v-else
                                            class="rounded-full px-2 py-0.5 text-[11px] font-medium"
                                            :class="signoffClass[version.client_signoff]"
                                            >Sign-off:
                                            {{ signoffLabel(version.client_signoff) }}</span
                                        >
                                    </div>
                                    <p v-if="version.reason" class="mt-1 text-sm text-text-primary">
                                        {{ version.reason }}
                                    </p>
                                    <p class="mt-0.5 text-xs text-text-tertiary tabular-nums">
                                        {{ formatHoursLabel(version.total_seconds) }}
                                        <template v-if="money(version.total_billable)">
                                            · bill {{ money(version.total_billable) }}
                                        </template>
                                        <template v-if="money(version.total_cost)">
                                            · cost {{ money(version.total_cost) }}
                                        </template>
                                        · {{ createdLabel(version) }}
                                    </p>
                                </div>

                                <div
                                    v-if="selectedId === version.id"
                                    class="mt-2"
                                    data-testid="plan_history_diff">
                                    <div
                                        v-if="detailLoading && !detail"
                                        class="flex justify-center py-3">
                                        <LoadingSpinner />
                                    </div>
                                    <template v-else-if="detail && detail.id === version.id">
                                        <p class="mb-1.5 text-xs text-text-secondary">
                                            <template v-if="detail.previous_version">
                                                Compared with v{{ detail.previous_version.number }}
                                            </template>
                                            <template v-else>First version</template>
                                        </p>
                                        <p
                                            v-if="detail.diff.change_count === 0"
                                            class="text-xs text-text-tertiary">
                                            No line changes.
                                        </p>
                                        <PlanDiffList v-else :diff="detail.diff" />
                                    </template>
                                </div>
                            </li>
                        </ul>
                    </div>
                </DialogContent>
            </DialogPortal>
        </Dialog>
    </template>
</template>
