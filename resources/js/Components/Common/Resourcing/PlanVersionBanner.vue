<script setup lang="ts">
import { computed, ref } from 'vue';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import DangerButton from '@/packages/ui/src/Buttons/DangerButton.vue';
import type { ProjectPlan } from '@/packages/api/src';
import { useNotificationsStore } from '@/utils/notification';
import { canApproveResourcing, canPlanResourcing } from '@/utils/permissions';
import PlanChangeDialog from './PlanChangeDialog.vue';
import { formatSignedHours, formatSignedMoney, planBannerState } from './planVersions';
import { usePlanVersionActions } from './usePlanVersions';

const props = defineProps<{
    plan: ProjectPlan;
    showMoney: boolean;
    formatMoney: (cents: number) => string;
    /** Saves queued cell edits first, so approve, save and discard see them. */
    flush?: () => Promise<void>;
}>();

const canApprove = canApproveResourcing();
const canPlan = canPlanResourcing();

const { approve, discard } = usePlanVersionActions(() => props.plan.project.id);
const { addNotification } = useNotificationsStore();

const state = computed(() => planBannerState(props.plan, { canApprove, canPlan }));

const changesText = computed(() => {
    const s = state.value;
    if (s.kind !== 'changes') return '';
    const parts = [`${s.count} change${s.count === 1 ? '' : 's'} since v${s.versionNumber}`];
    if (s.secondsDelta !== 0) parts.push(formatSignedHours(s.secondsDelta));
    if (props.showMoney && s.billableDelta) {
        parts.push(formatSignedMoney(s.billableDelta, props.formatMoney));
    }
    return parts.join(' · ');
});

const showApprove = ref(false);
const showDiscard = ref(false);
const showChange = ref(false);
const busy = ref(false);

async function flushEdits() {
    if (props.flush) await props.flush();
}

async function run(action: () => Promise<unknown>, close: () => void) {
    if (busy.value) return;
    busy.value = true;
    try {
        await flushEdits();
        await action();
        close();
    } catch {
        // The notification store showed the error.
    } finally {
        busy.value = false;
    }
}

function confirmApprove() {
    return run(approve, () => (showApprove.value = false));
}

function confirmDiscard() {
    return run(
        async () => {
            const response = await discard();
            addNotification('success', `Changes discarded. Back to v${response.version.number}.`);
        },
        () => (showDiscard.value = false)
    );
}

async function openChangeDialog() {
    await flushEdits();
    showChange.value = true;
}
</script>

<template>
    <div v-if="state.kind !== 'none'" data-testid="plan_version_banner">
        <div
            v-if="state.kind === 'approve'"
            class="flex flex-wrap items-center gap-3 rounded-lg border border-card-border bg-card-background px-4 py-2.5"
            data-banner="approve">
            <span class="flex-1 text-sm text-text-primary">
                This plan is {{ state.status === 'estimate' ? 'an estimate' : 'a draft' }}.
                <span class="text-text-secondary"
                    >Approve it to save a baseline and track changes from there.</span
                >
            </span>
            <PrimaryButton type="button" data-testid="plan_approve" @click="showApprove = true">
                Approve plan
            </PrimaryButton>
        </div>

        <div
            v-else-if="state.kind === 'changes'"
            class="flex flex-wrap items-center gap-3 rounded-lg border border-amber-500/40 bg-amber-500/10 px-4 py-2.5"
            data-banner="changes">
            <span class="flex-1 text-sm font-semibold text-text-primary tabular-nums">
                {{ changesText }}
            </span>
            <SecondaryButton
                v-if="state.canDiscard"
                data-testid="plan_discard"
                @click="showDiscard = true">
                Discard
            </SecondaryButton>
            <PrimaryButton
                v-if="state.canSave"
                type="button"
                data-testid="plan_save_change"
                @click="openChangeDialog">
                Save as change
            </PrimaryButton>
        </div>

        <DialogModal closeable :show="showApprove" max-width="lg" @close="showApprove = false">
            <template #title>Approve the plan?</template>
            <template #content>
                <div class="space-y-2" data-testid="plan_approve_dialog">
                    <p>
                        This saves the current plan as the <b>baseline (v0)</b>: every line with its
                        weekly hours, and the totals.
                    </p>
                    <p>
                        After that, edits are collected as unsaved changes. You save them as a
                        numbered change with a reason and the client's sign-off, or discard them to
                        go back to the last saved version.
                    </p>
                    <p v-if="plan.project.plan_status === 'estimate'">
                        The hours stop counting as tentative, except on lines marked tentative.
                    </p>
                </div>
            </template>
            <template #footer>
                <SecondaryButton @click="showApprove = false">Cancel</SecondaryButton>
                <PrimaryButton
                    class="ms-3"
                    :loading="busy"
                    data-testid="plan_approve_confirm"
                    @click="confirmApprove">
                    Approve plan
                </PrimaryButton>
            </template>
        </DialogModal>

        <DialogModal closeable :show="showDiscard" max-width="lg" @close="showDiscard = false">
            <template #title>Discard the unsaved changes?</template>
            <template #content>
                <div
                    v-if="state.kind === 'changes'"
                    class="space-y-2"
                    data-testid="plan_discard_dialog">
                    <p>
                        The plan goes back to <b>v{{ state.versionNumber }}</b
                        >. The {{ state.count }} change{{ state.count === 1 ? '' : 's' }} made since
                        then are lost:
                    </p>
                    <ul class="list-disc pl-5">
                        <li>lines added since v{{ state.versionNumber }} are removed,</li>
                        <li>removed lines come back,</li>
                        <li>
                            edited hours, notes and tentative flags return to their saved values.
                        </li>
                    </ul>
                    <p>The project dates don't change. This can't be undone.</p>
                </div>
            </template>
            <template #footer>
                <SecondaryButton @click="showDiscard = false">Cancel</SecondaryButton>
                <DangerButton
                    class="ms-3"
                    :disabled="busy"
                    data-testid="plan_discard_confirm"
                    @click="confirmDiscard">
                    Discard changes
                </DangerButton>
            </template>
        </DialogModal>

        <PlanChangeDialog
            v-if="state.kind === 'changes' && state.canSave"
            v-model:show="showChange"
            :plan="plan"
            :show-money="showMoney"
            :format-money="formatMoney" />
    </div>
</template>
