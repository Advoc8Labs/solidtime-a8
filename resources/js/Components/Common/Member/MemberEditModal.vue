<script setup lang="ts">
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import { computed, onMounted, ref, watch } from 'vue';
import type { Member, UpdateMemberBody } from '@/packages/api/src';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import { type MemberBillableKey, useMembersStore } from '@/utils/useMembers';
import BillableRateInput from '@/packages/ui/src/Input/BillableRateInput.vue';
import { Field, FieldLabel, FieldDescription } from '@/packages/ui/src/field';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/packages/ui/src';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/packages/ui/src/tooltip';
import MemberBillableRateModal from '@/Components/Common/Member/MemberBillableRateModal.vue';
import MemberRoleSelect from '@/Components/Common/Member/MemberRoleSelect.vue';
import MemberOwnershipTransferConfirmModal from '@/Components/Common/Member/MemberOwnershipTransferConfirmModal.vue';
import { getOrganizationCurrencyString } from '@/utils/money';
import BillableIcon from '@/packages/ui/src/Icons/BillableIcon.vue';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useBillableRatesLock } from '@/packages/ui/src/utils/useBillableRatesLock';
import MemberResourcingFields from '@/Components/Common/Resourcing/MemberResourcingFields.vue';
import MemberLeaveSection from '@/Components/Common/Resourcing/MemberLeaveSection.vue';
import {
    isAvailabilityWindowValid,
    memberResourcingBody,
    memberResourcingFormData,
} from '@/Components/Common/Resourcing/memberResourcingForm';
import { canViewResourcingCosts } from '@/utils/permissions';
import { useMembersQuery } from '@/utils/useMembersQuery';
import MemberUtilizationFields from '@/Components/Common/Utilization/MemberUtilizationFields.vue';
import {
    memberUtilizationBody,
    memberUtilizationFormData,
} from '@/Components/Common/Utilization/utilizationSettings';

const { updateMember } = useMembersStore();
const { organization } = useOrganizationQuery(getCurrentOrganizationId()!);
const show = defineModel('show', { default: false });
const saving = ref(false);

const props = defineProps<{
    member: Member;
}>();

const memberBody = ref<UpdateMemberBody>({
    // @ts-expect-error - The role value is always valid
    role: props.member.role,
    billable_rate: props.member.billable_rate,
});

// Capacity, type and availability for resourcing, saved together with the role and billable rate
const resourcingForm = ref(memberResourcingFormData(props.member));
// Utilization target and contract cap, saved together with the rest
const utilizationForm = ref(memberUtilizationFormData(props.member));
const showCostRate = canViewResourcingCosts();
// Fork: who approves this member's timesheet ('none' for nobody: owners and admins can still review it)
const NO_APPROVER = 'none';
const approverId = ref<string>(props.member.timesheet_approver_member_id ?? NO_APPROVER);
const { members } = useMembersQuery({ enabled: () => show.value });
const approverOptions = computed(() =>
    members.value
        .filter((m) => m.id !== props.member.id && !m.is_placeholder)
        .sort((a, b) => a.name.localeCompare(b.name))
);
watch(show, (isShown) => {
    // The modal stays mounted, start from the latest member data every time it opens
    if (isShown) {
        resourcingForm.value = memberResourcingFormData(props.member);
        approverId.value = props.member.timesheet_approver_member_id ?? NO_APPROVER;
        utilizationForm.value = memberUtilizationFormData(props.member);
    }
});
const resourcingValid = computed(() =>
    isAvailabilityWindowValid(
        resourcingForm.value.available_from,
        resourcingForm.value.available_until
    )
);

async function submitBillableRate() {
    if (memberBody.value.role === 'owner' && props.member.role !== 'owner') {
        show.value = false;
        showOwnershipTransferConfirmModal.value = true;
    } else {
        await submit();
    }
}

async function submit() {
    await updateMember(props.member.id, {
        ...memberBody.value,
        ...memberResourcingBody(resourcingForm.value, showCostRate),
        timesheet_approver_member_id: approverId.value === NO_APPROVER ? null : approverId.value,
        ...memberUtilizationBody(utilizationForm.value),
    });
    show.value = false;
    showBillableRateModal.value = false;
    showOwnershipTransferConfirmModal.value = false;
}

const showBillableRateModal = ref(false);
const showOwnershipTransferConfirmModal = ref(false);

function saveWithChecks() {
    if (!resourcingValid.value) {
        return;
    }
    if (memberBody.value.billable_rate !== props.member.billable_rate) {
        // make sure that the alert modal is not immediately submitted when user presses enter
        setTimeout(() => {
            showBillableRateModal.value = true;
        }, 0);
        show.value = false;
    } else if (memberBody.value.role === 'owner' && props.member.role !== 'owner') {
        show.value = false;
        showOwnershipTransferConfirmModal.value = true;
    } else {
        submitBillableRate();
    }
}

const { locked: billableRatesLocked } = useBillableRatesLock();

const billableRateSelect = ref<MemberBillableKey>('default-rate');

onMounted(() => {
    if (props.member.billable_rate !== null) {
        billableRateSelect.value = 'custom-rate';
    } else {
        billableRateSelect.value = 'default-rate';
    }
});
watch(billableRateSelect, () => {
    if (billableRateSelect.value === 'default-rate') {
        memberBody.value.billable_rate = null;
    } else if (billableRateSelect.value === 'custom-rate') {
        if (!memberBody.value.billable_rate) {
            memberBody.value.billable_rate = organization.value?.billable_rate ?? 0;
        }
    }
});

const displayedRate = computed({
    get() {
        if (billableRateSelect.value === 'default-rate') {
            return organization.value?.billable_rate ?? null;
        }
        return memberBody.value.billable_rate;
    },
    set(value: number | null) {
        if (billableRateSelect.value === 'custom-rate') {
            memberBody.value.billable_rate = value;
        }
    },
});

const roleDescriptionTexts = {
    'owner':
        'The owner has full access of the organization. The owner is the only role that can: delete the organization, transfer the ownership to another user and access to the billing settings',
    'admin':
        'The admin has full access to the organization, except for the stuff that only the owner can do.',
    'manager':
        'The manager has full access to projects, clients, tags, time entries, and reports, but can not manage the organization or the users.',
    'employee':
        'An employee is a user that is only using the application to track time, but has no administrative rights.',
    'placeholder':
        'Placeholder users can not do anything in the organization. They are not billed and can be used to remove users from the organization without deleting their time entries.',
};

const roleDescription = computed(() => {
    if (memberBody.value.role && memberBody.value.role in roleDescriptionTexts) {
        return roleDescriptionTexts[memberBody.value.role];
    }
    return '';
});
</script>

<template>
    <MemberBillableRateModal
        v-model:saving="saving"
        v-model:show="showBillableRateModal"
        :member-name="member.name"
        :new-billable-rate="memberBody.billable_rate"
        @submit="submitBillableRate"></MemberBillableRateModal>
    <MemberOwnershipTransferConfirmModal
        v-model:show="showOwnershipTransferConfirmModal"
        :member-name="member.name"
        @submit="submit"></MemberOwnershipTransferConfirmModal>
    <DialogModal closeable :show="show" @close="show = false" @submit="saveWithChecks()">
        <template #title>
            <div class="flex space-x-2">
                <span> Update Member </span>
            </div>
        </template>

        <template #content>
            <div class="pb-5 pt-2 divide-y divide-border-secondary">
                <div class="pb-5">
                    <Field>
                        <FieldLabel for="role">Role</FieldLabel>
                        <MemberRoleSelect v-model="memberBody.role" name="role"></MemberRoleSelect>
                        <FieldDescription v-if="roleDescription">{{
                            roleDescription
                        }}</FieldDescription>
                    </Field>
                </div>
                <div class="py-5">
                    <Field>
                        <FieldLabel for="timesheetApprover">Timesheet approver</FieldLabel>
                        <Select v-model="approverId">
                            <SelectTrigger
                                id="timesheetApprover"
                                data-testid="member_approver_select">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem :value="NO_APPROVER">Nobody</SelectItem>
                                <SelectItem
                                    v-for="option in approverOptions"
                                    :key="option.id"
                                    :value="option.id">
                                    {{ option.name }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <FieldDescription>
                            Gets this member's submitted timesheets to approve. Owners and admins
                            can review every timesheet. With an approver set, the member gets a
                            reminder to submit on Friday afternoon and Monday morning.
                        </FieldDescription>
                    </Field>
                </div>
                <div class="pt-5">
                    <Field>
                        <FieldLabel :icon="BillableIcon" for="billableRateType"
                            >Billable Rate</FieldLabel
                        >
                        <BillableRateInput
                            v-if="billableRatesLocked"
                            v-model="displayedRate"
                            :currency="getOrganizationCurrencyString()"
                            name="memberBillableRate" />
                        <div v-else class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                            <Select v-model="billableRateSelect">
                                <SelectTrigger id="billableRateType">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="default-rate">Default Rate</SelectItem>
                                    <SelectItem value="custom-rate">Custom Rate</SelectItem>
                                </SelectContent>
                            </Select>
                            <TooltipProvider v-if="billableRateSelect === 'default-rate'">
                                <Tooltip>
                                    <TooltipTrigger as-child>
                                        <div>
                                            <BillableRateInput
                                                v-model="displayedRate"
                                                :currency="getOrganizationCurrencyString()"
                                                disabled
                                                name="memberBillableRate" />
                                        </div>
                                    </TooltipTrigger>
                                    <TooltipContent
                                        >Uses the default rate of the organization</TooltipContent
                                    >
                                </Tooltip>
                            </TooltipProvider>
                            <BillableRateInput
                                v-else
                                v-model="displayedRate"
                                focus
                                :currency="getOrganizationCurrencyString()"
                                name="memberBillableRate"
                                @keydown.enter="saveWithChecks()" />
                        </div>
                    </Field>
                </div>
                <div class="pt-5 pb-5">
                    <h3 class="text-sm font-semibold text-text-primary mb-3">Resourcing</h3>
                    <MemberResourcingFields
                        v-model="resourcingForm"
                        :show-cost-rate="showCostRate"></MemberResourcingFields>
                </div>
                <div class="pt-5 pb-5">
                    <h3 class="text-sm font-semibold text-text-primary mb-3">Utilization</h3>
                    <MemberUtilizationFields
                        v-model="utilizationForm"
                        :employment-type="resourcingForm.employment_type"
                        :job-title="resourcingForm.job_title"
                        :department="resourcingForm.department"
                        :active="show"></MemberUtilizationFields>
                </div>
                <div class="pt-5">
                    <h3 class="text-sm font-semibold text-text-primary">Leave</h3>
                    <p class="text-text-tertiary mt-1 mb-3">
                        Leave is saved right away and sets the capacity to zero on those days.
                    </p>
                    <MemberLeaveSection v-if="show" :member-id="member.id"></MemberLeaveSection>
                </div>
            </div>
        </template>
        <template #footer>
            <SecondaryButton @click="show = false"> Cancel</SecondaryButton>

            <PrimaryButton
                class="ms-3"
                :class="{ 'opacity-25': saving }"
                :disabled="saving || !resourcingValid"
                @click="saveWithChecks()">
                Update Member
            </PrimaryButton>
        </template>
    </DialogModal>
</template>

<style scoped></style>
