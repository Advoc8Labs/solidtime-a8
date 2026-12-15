<script setup lang="ts">
import TimesheetCopyLastWeekMenu from '@/Components/Timesheet/TimesheetCopyLastWeekMenu.vue';

defineProps<{
    busy: boolean;
}>();

defineEmits<{
    (e: 'copy-rows'): void;
    (e: 'copy-with-time'): void;
}>();
</script>

<template>
    <div class="mt-2 flex items-center pl-4 pr-4">
        <TimesheetCopyLastWeekMenu
            :busy="busy"
            @copy-rows="$emit('copy-rows')"
            @copy-with-time="$emit('copy-with-time')" />
    </div>
</template>
