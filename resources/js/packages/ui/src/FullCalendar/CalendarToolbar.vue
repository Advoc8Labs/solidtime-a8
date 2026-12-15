<script setup lang="ts">
import { computed } from 'vue';
import { PlusIcon } from '@heroicons/vue/16/solid';
import { Tabs, TabsList } from '../tabs';
import TabBarItem from '../TabBar/TabBarItem.vue';
import DateRangeNavigator from '../Input/DateRangeNavigator.vue';
import CalendarSettingsPopover from './CalendarSettingsPopover.vue';
import { Button } from '../Buttons';
import Hint from '../tooltip/Hint.vue';
import type { CalendarSettings } from './calendarSettings';

const props = defineProps<{
    rangeLabel: string;
    activeView: string;
    settings: CalendarSettings;
}>();

const emit = defineEmits<{
    prev: [];
    next: [];
    today: [];
    'add-time': [];
    'change-view': [view: string];
    'update:settings': [value: CalendarSettings];
}>();

// A8: say what the arrows and the label do in the current view
const unit = computed(() => (props.activeView === 'timeGridDay' ? 'day' : 'week'));
</script>

<template>
    <div class="flex items-center justify-between bg-default-background px-2 py-1.5">
        <DateRangeNavigator
            :label="rangeLabel"
            trigger-test-id="calendar-title"
            trigger-aria-label="today"
            :previous-hint="`Previous ${unit}`"
            :next-hint="`Next ${unit}`"
            :trigger-hint="unit === 'day' ? 'Go to today' : 'Go to this week'"
            @previous="emit('prev')"
            @next="emit('next')"
            @select="emit('today')" />

        <!-- Right: Add time + View switcher + Settings -->
        <div class="flex items-center gap-1">
            <!-- A8: log time without dragging on the grid -->
            <Hint text="Log time you already worked on the selected day">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    data-testid="calendar_add_time"
                    @click="emit('add-time')">
                    <PlusIcon class="h-4 w-4" aria-hidden="true" />
                    Add time
                </Button>
            </Hint>
            <Tabs
                :model-value="activeView"
                @update:model-value="(v) => emit('change-view', String(v))">
                <TabsList class="flex items-center space-x-0.5 sm:space-x-1">
                    <TabBarItem value="timeGridWeek">week</TabBarItem>
                    <TabBarItem value="timeGridDay">day</TabBarItem>
                </TabsList>
            </Tabs>
            <CalendarSettingsPopover
                :settings="settings"
                @update:settings="(v) => emit('update:settings', v)" />
        </div>
    </div>
</template>
