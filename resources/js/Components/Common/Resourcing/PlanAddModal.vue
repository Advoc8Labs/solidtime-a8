<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import { Field, FieldLabel } from '@/packages/ui/src/field';
import ResourcingDateInput from '@/Components/Common/Resourcing/ResourcingDateInput.vue';
import { useMembersQuery } from '@/utils/useMembersQuery';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import type { CreateAllocationBody, PlanLine, ProjectPlan } from '@/packages/api/src';
import { formatHours, parseHoursInput, previewFit, type PlanAddMode } from './planGrid';

const props = defineProps<{
    plan: ProjectPlan;
    mode: PlanAddMode;
    /** The role line to assign, in assign mode. */
    line?: PlanLine | null;
}>();

const show = defineModel<boolean>('show', { default: false });

const emit = defineEmits<{
    create: [body: CreateAllocationBody];
    assign: [line: PlanLine, memberId: string];
}>();

const dayjs = getDayJsInstance();

const kind = ref<'person' | 'role'>('person');
const search = ref('');
const memberId = ref<string | null>(null);
const roleLabel = ref('');
const totalText = ref('');
const startsOn = ref<string | null>(null);
const endsOn = ref<string | null>(null);
const saving = ref(false);

const isAssign = computed(() => props.mode === 'assign');

watch(show, (open) => {
    if (!open) return;
    kind.value = props.mode === 'role' ? 'role' : 'person';
    search.value = isAssign.value ? (props.line?.role_label ?? '') : '';
    memberId.value = null;
    roleLabel.value = '';
    totalText.value = '';
    startsOn.value = props.plan.project.starts_on;
    endsOn.value = props.plan.project.ends_on;
    saving.value = false;
});

const { members, isLoading: membersLoading } = useMembersQuery({ enabled: () => show.value });

const plannedMemberIds = computed(
    () => new Set(props.plan.lines.map((line) => line.member_id).filter(Boolean))
);

const candidates = computed(() => {
    const term = search.value.trim().toLowerCase();
    return members.value
        .filter(
            (member) =>
                term === '' ||
                member.name.toLowerCase().includes(term) ||
                (member.job_title ?? '').toLowerCase().includes(term) ||
                (member.department ?? '').toLowerCase().includes(term)
        )
        .sort((a, b) => {
            const aPlanned = plannedMemberIds.value.has(a.id) ? 1 : 0;
            const bPlanned = plannedMemberIds.value.has(b.id) ? 1 : 0;
            return aPlanned - bPlanned || a.name.localeCompare(b.name);
        });
});

const selectedMember = computed(() => members.value.find((m) => m.id === memberId.value) ?? null);

const totalSeconds = computed(() => parseHoursInput(totalText.value));
const totalInvalid = computed(() => totalText.value.trim() !== '' && totalSeconds.value === null);
const datesInvalid = computed(
    () => !!startsOn.value && !!endsOn.value && endsOn.value < startsOn.value
);

/**
 * "Fits" preview: only when the plan already has this person's load (members[]). For anyone else the plan has
 * no capacity data, so only the per-week figure is shown.
 */
const preview = computed(() => {
    if (isAssign.value || !totalSeconds.value || !startsOn.value || !endsOn.value) return null;
    if (datesInvalid.value) return null;
    const memberWeeks =
        kind.value === 'person' && memberId.value
            ? (props.plan.members.find((m) => m.member_id === memberId.value)?.weeks ?? null)
            : null;
    const fit = previewFit(
        totalSeconds.value,
        startsOn.value,
        endsOn.value,
        memberWeeks,
        props.plan.project.plan_status === 'estimate'
    );
    return fit ? { ...fit, judged: memberWeeks !== null } : null;
});

const canSubmit = computed(() => {
    if (saving.value || totalInvalid.value || datesInvalid.value) return false;
    if (isAssign.value) return !!memberId.value;
    if (kind.value === 'person') {
        return !!memberId.value && !plannedMemberIds.value.has(memberId.value);
    }
    return roleLabel.value.trim() !== '';
});

const title = computed(() =>
    isAssign.value
        ? `Pick a person for ${props.line?.role_label ?? 'this role'}`
        : `Add to ${props.plan.project.name} plan`
);

const submitLabel = computed(() => {
    if (isAssign.value)
        return selectedMember.value ? `Assign ${selectedMember.value.name}` : 'Assign';
    if (kind.value === 'role') return 'Add role';
    return selectedMember.value ? `Add ${selectedMember.value.name}` : 'Add person';
});

function submit() {
    if (!canSubmit.value) return;
    saving.value = true;
    if (isAssign.value && props.line && memberId.value) {
        emit('assign', props.line, memberId.value);
        return;
    }
    const body: CreateAllocationBody =
        kind.value === 'person'
            ? { member_id: memberId.value }
            : { member_id: null, role_label: roleLabel.value.trim() };
    if (totalSeconds.value) {
        body.total_seconds = totalSeconds.value;
        body.starts_on = startsOn.value;
        body.ends_on = endsOn.value;
    }
    emit('create', body);
}

/** Called by the parent when the request finished (closes on success). */
function done(success: boolean) {
    saving.value = false;
    if (success) show.value = false;
}

defineExpose({ done });

function employmentLabel(type: string): string {
    return type === 'freelance' ? 'Freelance' : type === 'crew' ? 'Crew' : 'FTE';
}

function weeklyCapacityLabel(seconds: number | null): string {
    return `${formatHours(seconds ?? 40 * 3600)} h/wk`;
}
</script>

<template>
    <DialogModal closeable :show="show" @close="show = false" @submit="submit">
        <template #title>{{ title }}</template>
        <template #content>
            <div class="space-y-4" data-testid="plan_add_modal">
                <div class="flex items-center gap-2">
                    <TextInput
                        v-if="kind === 'person' || isAssign"
                        v-model="search"
                        class="flex-1"
                        placeholder="Search people, job titles or departments"
                        aria-label="Search people" />
                    <TextInput
                        v-else
                        v-model="roleLabel"
                        class="flex-1"
                        placeholder="Role, e.g. Designer"
                        aria-label="Role" />
                    <div
                        v-if="!isAssign"
                        class="flex shrink-0 rounded-md border border-input-border overflow-hidden text-xs"
                        role="radiogroup"
                        aria-label="Line type">
                        <button
                            type="button"
                            role="radio"
                            :aria-checked="kind === 'person'"
                            class="px-3 py-2"
                            :class="
                                kind === 'person'
                                    ? 'bg-tab-background text-text-primary font-semibold'
                                    : 'text-text-secondary'
                            "
                            @click="kind = 'person'">
                            Person
                        </button>
                        <button
                            type="button"
                            role="radio"
                            :aria-checked="kind === 'role'"
                            class="px-3 py-2 border-l border-input-border"
                            :class="
                                kind === 'role'
                                    ? 'bg-tab-background text-text-primary font-semibold'
                                    : 'text-text-secondary'
                            "
                            @click="kind = 'role'">
                            Role only
                        </button>
                    </div>
                </div>

                <div
                    v-if="kind === 'person' || isAssign"
                    class="max-h-60 overflow-y-auto rounded-lg border border-card-border divide-y divide-card-background-separator"
                    role="radiogroup"
                    aria-label="People">
                    <p v-if="membersLoading" class="px-3 py-3 text-sm text-text-tertiary">
                        Loading people…
                    </p>
                    <p
                        v-else-if="candidates.length === 0"
                        class="px-3 py-3 text-sm text-text-tertiary">
                        No one matches “{{ search }}”.
                    </p>
                    <label
                        v-for="member in candidates"
                        :key="member.id"
                        class="flex items-center gap-3 px-3 py-2 cursor-pointer"
                        :class="[
                            memberId === member.id ? 'bg-accent-300/10' : '',
                            plannedMemberIds.has(member.id) ? 'opacity-50 cursor-not-allowed' : '',
                        ]">
                        <input
                            v-model="memberId"
                            type="radio"
                            name="planMember"
                            :value="member.id"
                            :disabled="plannedMemberIds.has(member.id)"
                            :aria-label="member.name" />
                        <span class="flex-1 min-w-0">
                            <span class="block text-sm font-medium text-text-primary truncate">
                                {{ member.name }}
                                <span
                                    class="ml-1 rounded-full bg-secondary px-1.5 text-[11px] font-normal text-text-secondary"
                                    >{{ employmentLabel(member.employment_type) }}
                                    {{ weeklyCapacityLabel(member.weekly_capacity) }}</span
                                >
                                <span
                                    v-if="member.is_placeholder"
                                    class="ml-1 rounded-full border border-dashed border-border-secondary px-1.5 text-[11px] font-normal text-text-secondary"
                                    >placeholder</span
                                >
                            </span>
                            <span class="block text-xs text-text-tertiary truncate">
                                <template v-if="plannedMemberIds.has(member.id)"
                                    >Already on this plan</template
                                >
                                <template v-else>{{
                                    [member.job_title, member.department]
                                        .filter(Boolean)
                                        .join(' · ')
                                }}</template>
                            </span>
                        </span>
                    </label>
                </div>

                <template v-if="!isAssign">
                    <div class="grid grid-cols-3 gap-3">
                        <Field>
                            <FieldLabel for="planAddTotal">Total hours</FieldLabel>
                            <TextInput
                                id="planAddTotal"
                                v-model="totalText"
                                inputmode="decimal"
                                placeholder="e.g. 120" />
                        </Field>
                        <Field>
                            <FieldLabel for="planAddFrom">From</FieldLabel>
                            <ResourcingDateInput id="planAddFrom" v-model="startsOn" clearable />
                        </Field>
                        <Field>
                            <FieldLabel for="planAddTo">To</FieldLabel>
                            <ResourcingDateInput id="planAddTo" v-model="endsOn" clearable />
                        </Field>
                    </div>
                    <div class="grid grid-cols-3 gap-3">
                        <Field>
                            <FieldLabel for="planAddSpread">Spread</FieldLabel>
                            <select
                                id="planAddSpread"
                                disabled
                                class="h-9 rounded-md border-input-border bg-input-background text-sm text-text-primary disabled:opacity-70">
                                <option>Evenly</option>
                            </select>
                        </Field>
                    </div>
                    <p v-if="totalInvalid" class="text-sm text-red-500">
                        Type the total in hours, e.g. 120 or 7.5.
                    </p>
                    <p v-if="datesInvalid" class="text-sm text-red-500">“To” is before “From”.</p>
                    <p
                        v-if="totalSeconds && (!startsOn || !endsOn) && !plan.project.starts_on"
                        class="text-xs text-text-tertiary">
                        Set From and To (or the project dates) so the total can be spread.
                    </p>

                    <div
                        v-if="preview"
                        class="rounded-lg border border-card-border bg-secondary px-3 py-2 text-sm flex gap-2 items-center"
                        data-testid="plan_add_preview">
                        <template v-if="preview.judged">
                            <span v-if="preview.fits" class="font-semibold text-green-500"
                                >✓ Fits</span
                            >
                            <span v-else class="font-semibold text-red-500"
                                >Over in the week of
                                {{ dayjs(preview.firstOverWeek!).format('MMM D') }}</span
                            >
                        </template>
                        <span class="text-text-secondary"
                            >≈ {{ formatHours(preview.perWeekSeconds) || '0' }} h a week for
                            {{ preview.weeks }} week{{ preview.weeks === 1 ? '' : 's' }}</span
                        >
                    </div>
                </template>
            </div>
        </template>
        <template #footer>
            <SecondaryButton @click="show = false">Cancel</SecondaryButton>
            <PrimaryButton class="ms-3" :disabled="!canSubmit" @click="submit">
                {{ submitLabel }}
            </PrimaryButton>
        </template>
    </DialogModal>
</template>
