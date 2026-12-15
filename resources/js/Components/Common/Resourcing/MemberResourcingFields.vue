<script setup lang="ts">
import { computed } from 'vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import { Field, FieldDescription, FieldLabel } from '@/packages/ui/src/field';
import { weekdayOptions } from '@/utils/weekdays';
import { getOrganizationCurrencyString } from '@/utils/money';
import ResourcingDateInput from '@/Components/Common/Resourcing/ResourcingDateInput.vue';
import {
    amountToCents,
    centsToAmount,
    DEFAULT_WEEKLY_CAPACITY_HOURS,
    employmentTypeOptions,
    isAvailabilityWindowValid,
    MAX_WEEKLY_CAPACITY_HOURS,
    type MemberResourcingFormData,
    toggleWorkingDay,
} from '@/Components/Common/Resourcing/memberResourcingForm';
import type { Weekday } from '@/packages/api/src';
import InfoTip from '@/packages/ui/src/tooltip/InfoTip.vue';

const props = defineProps<{
    showCostRate: boolean;
    // A8: departments already used in the organization, suggested while typing
    departmentOptions?: string[];
}>();

const form = defineModel<MemberResourcingFormData>({ required: true });

const capacity = computed({
    get: () => form.value.weekly_capacity_hours,
    set: (value: number | string | null) => {
        if (value === null || value === '') {
            form.value.weekly_capacity_hours = null;
            return;
        }
        const hours = Number(String(value).replace(',', '.'));
        form.value.weekly_capacity_hours = Number.isFinite(hours) ? hours : null;
    },
});

const costRate = computed({
    get: () => centsToAmount(form.value.cost_rate),
    set: (value: number | string | null) => {
        form.value.cost_rate = amountToCents(value);
    },
});

function toggleDay(day: Weekday) {
    form.value.working_days = toggleWorkingDay(form.value.working_days, day);
}

const availabilityValid = computed(() =>
    isAvailabilityWindowValid(form.value.available_from, form.value.available_until)
);
</script>

<template>
    <div class="space-y-4">
        <Field>
            <FieldLabel id="memberEmploymentTypeLabel">Type</FieldLabel>
            <div
                role="radiogroup"
                aria-labelledby="memberEmploymentTypeLabel"
                class="grid grid-cols-3 rounded-md border border-input-border overflow-hidden">
                <button
                    v-for="option in employmentTypeOptions"
                    :key="option.value"
                    type="button"
                    role="radio"
                    :aria-checked="form.employment_type === option.value"
                    :data-state="form.employment_type === option.value ? 'active' : 'inactive'"
                    class="h-9 text-sm font-medium text-text-tertiary hover:text-text-primary border-r last:border-r-0 border-input-border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-ring data-[state=active]:bg-tab-background data-[state=active]:text-text-primary"
                    @click="form.employment_type = option.value">
                    {{ option.label }}
                </button>
            </div>
        </Field>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <Field>
                <div class="flex items-center gap-1">
                    <FieldLabel for="memberJobTitle">Job title</FieldLabel>
                    <InfoTip
                        label="Job title"
                        text="Used to match this person to roles in project plans. Use the same wording as plan roles." />
                </div>
                <TextInput
                    id="memberJobTitle"
                    v-model="form.job_title"
                    name="memberJobTitle"
                    maxlength="255"
                    placeholder="e.g. Video Editor" />
            </Field>
            <Field>
                <div class="flex items-center gap-1">
                    <FieldLabel for="memberDepartment">Department</FieldLabel>
                    <InfoTip
                        label="Department"
                        text="Groups people in the Departments report. Spell it the same for everyone." />
                </div>
                <TextInput
                    id="memberDepartment"
                    v-model="form.department"
                    name="memberDepartment"
                    maxlength="255"
                    list="memberDepartmentOptions"
                    autocomplete="off"
                    placeholder="e.g. Content" />
                <datalist id="memberDepartmentOptions">
                    <option
                        v-for="department in props.departmentOptions ?? []"
                        :key="department"
                        :value="department"></option>
                </datalist>
            </Field>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <Field>
                <FieldLabel for="memberWeeklyCapacity">Capacity (hours / week)</FieldLabel>
                <TextInput
                    id="memberWeeklyCapacity"
                    v-model="capacity"
                    name="memberWeeklyCapacity"
                    type="number"
                    min="0"
                    :max="MAX_WEEKLY_CAPACITY_HOURS"
                    step="0.5"
                    :placeholder="`${DEFAULT_WEEKLY_CAPACITY_HOURS} (default)`" />
            </Field>
            <Field v-if="props.showCostRate">
                <FieldLabel for="memberCostRate"
                    >Cost rate ({{ getOrganizationCurrencyString() }} / hour)</FieldLabel
                >
                <TextInput
                    id="memberCostRate"
                    v-model="costRate"
                    name="memberCostRate"
                    type="number"
                    min="0"
                    step="0.01"
                    placeholder="No cost rate" />
            </Field>
        </div>

        <Field>
            <FieldLabel id="memberWorkingDaysLabel">Working days</FieldLabel>
            <div
                role="group"
                aria-labelledby="memberWorkingDaysLabel"
                class="flex flex-wrap gap-1.5">
                <button
                    v-for="day in weekdayOptions"
                    :key="day.value"
                    type="button"
                    :aria-pressed="form.working_days.includes(day.value)"
                    :aria-label="day.label"
                    :data-state="form.working_days.includes(day.value) ? 'active' : 'inactive'"
                    class="h-9 w-12 rounded-md border border-input-border text-sm font-medium text-text-tertiary hover:text-text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring data-[state=active]:bg-tab-background data-[state=active]:text-text-primary data-[state=active]:border-text-tertiary"
                    @click="toggleDay(day.value)">
                    {{ day.label.slice(0, 3) }}
                </button>
            </div>
            <FieldDescription
                >Capacity is spread over these days. Leave and public holidays reduce
                it.</FieldDescription
            >
        </Field>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <Field>
                <FieldLabel for="memberAvailableFrom">Available from</FieldLabel>
                <ResourcingDateInput
                    id="memberAvailableFrom"
                    v-model="form.available_from"
                    placeholder="No limit"
                    clearable />
            </Field>
            <Field>
                <FieldLabel for="memberAvailableUntil">Available until</FieldLabel>
                <ResourcingDateInput
                    id="memberAvailableUntil"
                    v-model="form.available_until"
                    placeholder="No limit"
                    clearable />
            </Field>
        </div>
        <p v-if="!availabilityValid" class="text-sm text-destructive">
            "Available until" can not be before "Available from".
        </p>
    </div>
</template>
