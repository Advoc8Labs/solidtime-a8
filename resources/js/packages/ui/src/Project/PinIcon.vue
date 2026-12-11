<script setup lang="ts">
defineProps<{ filled?: boolean }>();
</script>

<template>
    <svg
        viewBox="0 0 16 16"
        :fill="filled ? 'currentColor' : 'none'"
        stroke="currentColor"
        stroke-width="1.4"
        stroke-linejoin="round"
        stroke-linecap="round"
        aria-hidden="true">
        <path d="M10.2 1.8 14.2 5.8 11.6 7.1 9.4 10.8 9.6 12.6 3.4 6.4 5.2 6.6 8.9 4.4Z" />
        <path d="M6.5 9.5 2 14" fill="none" />
    </svg>
</template>
