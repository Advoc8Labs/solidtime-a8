<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
</script>

<template>
    <Link href="/" aria-label="A8 Time - Solidtime home" class="flex flex-col items-center gap-2">
        <ApplicationLogo class="w-72 max-w-full" />
        <span class="text-sm font-medium text-text-secondary">A8 Time - Solidtime</span>
    </Link>
</template>
