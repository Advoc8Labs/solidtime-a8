<script setup lang="ts">
import { computed } from 'vue';
import Dropdown from '@/packages/ui/src/Input/Dropdown.vue';
import { colors } from '@/packages/ui/src/utils/color';

const model = defineModel<string>({ default: '' });

// A8: the trigger takes the id of the "Colour" label, every swatch is a named button
withDefaults(defineProps<{ id?: string }>(), { id: 'color' });

const colorNames: Record<string, string> = {
    '#ef5350': 'red',
    '#ec407a': 'pink',
    '#ab47bc': 'purple',
    '#7e57c2': 'deep purple',
    '#5c6bc0': 'indigo',
    '#42a5f5': 'blue',
    '#29b6f6': 'light blue',
    '#26c6da': 'cyan',
    '#26a69a': 'teal',
    '#66bb6a': 'green',
    '#9ccc65': 'light green',
    '#d4e157': 'lime',
    '#ffee58': 'yellow',
    '#ffca28': 'amber',
    '#ffa726': 'orange',
    '#ff7043': 'deep orange',
    '#8d6e63': 'brown',
    '#bdbdbd': 'grey',
    '#78909c': 'blue grey',
};

function colorName(color: string) {
    return colorNames[color.toLowerCase()] ?? color;
}

const triggerLabel = computed(() =>
    model.value ? `Project colour: ${colorName(model.value)}` : 'Project colour'
);
</script>

<template>
    <div>
        <Dropdown align="center">
            <template #trigger>
                <button
                    :id="id"
                    type="button"
                    :aria-label="triggerLabel"
                    class="h-9 w-9 flex items-center justify-center bg-input-background hover:bg-tertiary transition rounded-full border border-input-border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                    <span
                        :style="{
                            backgroundColor: model,
                        }"
                        aria-hidden="true"
                        class="w-5 h-5 rounded-full cursor-pointer"></span>
                </button>
            </template>
            <template #content>
                <div class="text-text-primary grid grid-cols-6 gap-3 px-3 py-3">
                    <button
                        v-for="color in colors"
                        :key="color"
                        type="button"
                        :aria-label="`Colour ${colorName(color)}`"
                        :aria-pressed="model === color"
                        :style="{
                            backgroundColor: color,
                            boxShadow: `var(--tw-ring-inset) 0 0 0 calc(3px + var(--tw-ring-offset-width)) ${color}30`,
                        }"
                        class="w-4 h-4 rounded-full cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                        @click="model = color"></button>
                </div>
            </template>
        </Dropdown>
    </div>
</template>
