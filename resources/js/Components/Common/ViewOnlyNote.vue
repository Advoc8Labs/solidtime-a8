<script setup lang="ts">
// A8: on pages where the user can see the list but not change it, say so instead of offering empty menus
import { InformationCircleIcon } from '@heroicons/vue/20/solid';
</script>

<template>
    <p
        class="flex items-center gap-1.5 py-1 text-sm text-text-secondary"
        data-testid="view_only_note">
        <InformationCircleIcon class="h-4 w-4 shrink-0 text-icon-default" aria-hidden="true" />
        You can view these. Ask an admin to make changes.
    </p>
</template>
