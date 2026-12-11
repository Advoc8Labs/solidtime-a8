<script setup lang="ts">
import { computed, inject, ref, type ComputedRef } from 'vue';
import type { MemberLeaveKind, Organization } from '@/packages/api/src';
import { formatDate } from '@/packages/ui/src/utils/time';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import { Field, FieldLabel } from '@/packages/ui/src/field';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/packages/ui/src';
import { PlusIcon, TrashIcon } from '@heroicons/vue/16/solid';
import ResourcingDateInput from '@/Components/Common/Resourcing/ResourcingDateInput.vue';
import {
    isAvailabilityWindowValid,
    leaveKindLabel,
    leaveKindOptions,
} from '@/Components/Common/Resourcing/memberResourcingForm';
import { useMemberLeaveMutations, useMemberLeavesQuery } from '@/utils/useResourcingPeople';

const props = defineProps<{
    memberId: string;
}>();

const organization = inject<ComputedRef<Organization> | undefined>('organization', undefined);

const { leaves, isLoading } = useMemberLeavesQuery(() => props.memberId);
const { createLeave, deleteLeave } = useMemberLeaveMutations(() => props.memberId);

function formatLeaveDate(date: string): string {
    return formatDate(date, organization?.value?.date_format);
}

function leaveRange(startsOn: string, endsOn: string): string {
    if (startsOn === endsOn) {
        return formatLeaveDate(startsOn);
    }
    return `${formatLeaveDate(startsOn)} – ${formatLeaveDate(endsOn)}`;
}

const showForm = ref(false);
const newLeave = ref<{
    starts_on: string | null;
    ends_on: string | null;
    kind: MemberLeaveKind;
    note: string;
}>({ starts_on: null, ends_on: null, kind: 'holiday', note: '' });

function openForm() {
    newLeave.value = { starts_on: null, ends_on: null, kind: 'holiday', note: '' };
    showForm.value = true;
}

const rangeValid = computed(() =>
    isAvailabilityWindowValid(newLeave.value.starts_on, newLeave.value.ends_on)
);
const canAdd = computed(
    () => newLeave.value.starts_on !== null && newLeave.value.ends_on !== null && rangeValid.value
);

async function addLeave() {
    if (!canAdd.value || newLeave.value.starts_on === null || newLeave.value.ends_on === null) {
        return;
    }
    const note = newLeave.value.note.trim();
    try {
        await createLeave.mutateAsync({
            starts_on: newLeave.value.starts_on,
            ends_on: newLeave.value.ends_on,
            kind: newLeave.value.kind,
            note: note === '' ? null : note,
        });
        showForm.value = false;
    } catch {
        // The notification store already shows the error, keep the form open
    }
}

async function removeLeave(leaveId: string) {
    try {
        await deleteLeave.mutateAsync(leaveId);
    } catch {
        // The notification store already shows the error
    }
}
</script>

<template>
    <div class="space-y-3">
        <div class="rounded-lg border border-border-secondary divide-y divide-border-secondary">
            <div v-if="isLoading" class="flex justify-center py-3">
                <LoadingSpinner />
            </div>
            <div
                v-else-if="leaves.length === 0 && !showForm"
                class="px-3 py-2.5 text-text-tertiary">
                No leave booked.
            </div>
            <div
                v-for="leave in leaves"
                :key="leave.id"
                class="flex items-center justify-between gap-3 px-3 py-2"
                data-testid="member_leave_row">
                <div class="min-w-0">
                    <span class="text-text-primary">{{
                        leaveRange(leave.starts_on, leave.ends_on)
                    }}</span>
                    <span class="text-text-tertiary"> · {{ leaveKindLabel(leave.kind) }}</span>
                    <span v-if="leave.note" class="block truncate text-xs text-text-tertiary">{{
                        leave.note
                    }}</span>
                </div>
                <button
                    type="button"
                    class="shrink-0 rounded p-1.5 text-text-tertiary hover:text-text-primary hover:bg-black/5 dark:hover:bg-white/5 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50"
                    :aria-label="`Remove leave ${leaveRange(leave.starts_on, leave.ends_on)}`"
                    :disabled="deleteLeave.isPending.value"
                    @click="removeLeave(leave.id)">
                    <TrashIcon class="size-4" />
                </button>
            </div>
            <div v-if="showForm" class="space-y-3 p-3">
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <Field>
                        <FieldLabel for="newLeaveStartsOn">From</FieldLabel>
                        <ResourcingDateInput id="newLeaveStartsOn" v-model="newLeave.starts_on" />
                    </Field>
                    <Field>
                        <FieldLabel for="newLeaveEndsOn">To</FieldLabel>
                        <ResourcingDateInput id="newLeaveEndsOn" v-model="newLeave.ends_on" />
                    </Field>
                    <Field>
                        <FieldLabel for="newLeaveKind">Kind</FieldLabel>
                        <Select v-model="newLeave.kind">
                            <SelectTrigger id="newLeaveKind">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="option in leaveKindOptions"
                                    :key="option.value"
                                    :value="option.value"
                                    >{{ option.label }}</SelectItem
                                >
                            </SelectContent>
                        </Select>
                    </Field>
                </div>
                <Field>
                    <FieldLabel for="newLeaveNote">Note</FieldLabel>
                    <TextInput
                        id="newLeaveNote"
                        v-model="newLeave.note"
                        name="newLeaveNote"
                        maxlength="500"
                        placeholder="Optional" />
                </Field>
                <p v-if="!rangeValid" class="text-sm text-destructive">
                    "To" can not be before "From".
                </p>
                <div class="flex justify-end gap-2">
                    <SecondaryButton size="small" @click="showForm = false">Cancel</SecondaryButton>
                    <PrimaryButton
                        type="button"
                        :disabled="!canAdd || createLeave.isPending.value"
                        @click="addLeave">
                        Add leave
                    </PrimaryButton>
                </div>
            </div>
        </div>
        <SecondaryButton v-if="!showForm" size="small" :icon="PlusIcon" @click="openForm">
            Add leave
        </SecondaryButton>
    </div>
</template>
