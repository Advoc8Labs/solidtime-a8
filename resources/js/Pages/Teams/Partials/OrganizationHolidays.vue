<script setup lang="ts">
import { computed, inject, ref, type ComputedRef } from 'vue';
import ActionSection from '@/Components/ActionSection.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import { Field, FieldLabel } from '@/packages/ui/src/field';
import { TrashIcon } from '@heroicons/vue/16/solid';
import { formatDate } from '@/packages/ui/src/utils/time';
import type { Organization } from '@/packages/api/src';
import ResourcingDateInput from '@/Components/Common/Resourcing/ResourcingDateInput.vue';
import { useHolidayMutations, useHolidaysQuery } from '@/utils/useResourcingPeople';

const organization = inject<ComputedRef<Organization> | undefined>('organization', undefined);

const { holidays, isLoading } = useHolidaysQuery();
const { createHoliday, deleteHoliday } = useHolidayMutations();

const newDate = ref<string | null>(null);
const newName = ref('');

const canAdd = computed(() => newDate.value !== null && newName.value.trim() !== '');

function formatHolidayDate(date: string): string {
    return formatDate(date, organization?.value?.date_format);
}

async function addHoliday() {
    if (!canAdd.value || newDate.value === null) {
        return;
    }
    try {
        await createHoliday.mutateAsync({ date: newDate.value, name: newName.value.trim() });
        newDate.value = null;
        newName.value = '';
    } catch {
        // The notification store already shows the error (for example a holiday on the same date)
    }
}

async function removeHoliday(holidayId: string) {
    try {
        await deleteHoliday.mutateAsync(holidayId);
    } catch {
        // The notification store already shows the error
    }
}
</script>

<template>
    <ActionSection>
        <template #title>Public Holidays</template>
        <template #description>
            Days off for the whole organization. They reduce the capacity of FTE members in
            resourcing, freelancers and crew set their own availability.
        </template>

        <template #content>
            <div class="space-y-4 text-sm">
                <div
                    class="rounded-lg border border-border-secondary divide-y divide-border-secondary">
                    <div v-if="isLoading" class="flex justify-center py-3">
                        <LoadingSpinner />
                    </div>
                    <div v-else-if="holidays.length === 0" class="px-3 py-2.5 text-text-tertiary">
                        No holidays yet.
                    </div>
                    <div
                        v-for="holiday in holidays"
                        :key="holiday.id"
                        class="flex items-center justify-between gap-3 px-3 py-2"
                        data-testid="organization_holiday_row">
                        <div class="min-w-0 flex gap-3">
                            <span class="w-28 shrink-0 text-text-secondary">{{
                                formatHolidayDate(holiday.date)
                            }}</span>
                            <span class="truncate text-text-primary">{{ holiday.name }}</span>
                        </div>
                        <button
                            type="button"
                            class="shrink-0 rounded p-1.5 text-text-tertiary hover:text-text-primary hover:bg-black/5 dark:hover:bg-white/5 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50"
                            :aria-label="`Remove holiday ${holiday.name}`"
                            :disabled="deleteHoliday.isPending.value"
                            @click="removeHoliday(holiday.id)">
                            <TrashIcon class="size-4" />
                        </button>
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-[12rem_1fr_auto] gap-3 items-end">
                    <Field>
                        <FieldLabel for="newHolidayDate">Date</FieldLabel>
                        <ResourcingDateInput id="newHolidayDate" v-model="newDate" />
                    </Field>
                    <Field>
                        <FieldLabel for="newHolidayName">Name</FieldLabel>
                        <TextInput
                            id="newHolidayName"
                            v-model="newName"
                            name="newHolidayName"
                            maxlength="255"
                            placeholder="e.g. Christmas Day"
                            @keydown.enter="addHoliday" />
                    </Field>
                    <PrimaryButton
                        type="button"
                        :disabled="!canAdd || createHoliday.isPending.value"
                        @click="addHoliday">
                        Add holiday
                    </PrimaryButton>
                </div>
            </div>
        </template>
    </ActionSection>
</template>
