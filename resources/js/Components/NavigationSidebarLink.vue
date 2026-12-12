<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import type { Component } from 'vue';
defineProps<{
    title: string;
    icon?: Component;
    current?: boolean;
    href: string;
    // Fork: a count shown on the right, e.g. timesheets waiting for approval
    badge?: number;
}>();
</script>

<template>
    <Link :href="href" class="block group" prefetch>
        <div
            :class="[
                current
                    ? 'bg-menu-active text-text-primary'
                    : 'text-text-secondary group-hover:text-text-primary group-hover:bg-menu-active ',
                'group flex gap-x-2 rounded-md transition leading-6 py-0.5 px-2 font-medium text-sm items-center',
            ]">
            <component
                :is="icon"
                v-if="icon"
                :class="[
                    current ? 'text-icon-active' : 'text-icon-default group-hover:text-icon-active',
                    'transition h-4 w-4 shrink-0',
                ]"
                aria-hidden="true" />
            {{ title }}
            <span
                v-if="badge"
                class="ml-auto rounded-full bg-accent-500/15 px-1.5 text-[11px] font-semibold leading-4 text-accent-400">
                {{ badge }}
            </span>
        </div>
    </Link>
</template>

<style scoped></style>
