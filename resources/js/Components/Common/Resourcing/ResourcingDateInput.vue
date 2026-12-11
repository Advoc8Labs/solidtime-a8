<script setup lang="ts">
import { computed, inject, ref, type ComputedRef } from 'vue';
import { formatDate, firstDayIndex, type WeekStartDay } from '@/packages/ui/src/utils/time';
import { Popover, PopoverContent, PopoverTrigger } from '@/packages/ui/src/popover';
import { Calendar } from '@/packages/ui/src';
import { Button } from '@/packages/ui/src/Buttons';
import { CalendarIcon, XIcon } from '@lucide/vue';
import { parseDate, type DateValue } from '@internationalized/date';
import type { Organization } from '@/packages/api/src';

// A calendar date without a time (YYYY-MM-DD), unlike DatePicker which edits a timestamp
const props = defineProps<{
    id?: string;
    placeholder?: string;
    clearable?: boolean;
}>();

const model = defineModel<string | null>({ default: null });

const open = ref(false);
const organization = inject<ComputedRef<Organization> | undefined>('organization', undefined);
const weekStartsOn = computed((): WeekStartDay => firstDayIndex.value as WeekStartDay);

const calendarDate = computed(() => (model.value ? parseDate(model.value) : undefined));
const displayDate = computed(() =>
    model.value ? formatDate(model.value, organization?.value?.date_format) : ''
);

function select(date: DateValue | undefined) {
    if (!date) return;
    model.value = date.toString();
    open.value = false;
}

function clear() {
    model.value = null;
}
</script>

<template>
    <Popover v-model:open="open">
        <PopoverTrigger as-child>
            <Button :id="props.id" variant="input" class="w-full justify-start px-2 gap-1.5">
                <CalendarIcon class="!size-3 text-muted-foreground" />
                <span class="flex-1 text-left" :class="{ 'text-text-tertiary': !displayDate }">{{
                    displayDate || props.placeholder || 'Pick a date'
                }}</span>
                <span
                    v-if="props.clearable && model"
                    role="button"
                    aria-label="Clear date"
                    class="hover:bg-muted rounded p-0.5 transition-colors"
                    @click.stop="clear">
                    <XIcon class="size-3" />
                </span>
            </Button>
        </PopoverTrigger>
        <PopoverContent class="w-auto p-0" align="start">
            <Calendar
                mode="single"
                :model-value="calendarDate"
                :week-starts-on="weekStartsOn"
                @update:model-value="select" />
        </PopoverContent>
    </Popover>
</template>
