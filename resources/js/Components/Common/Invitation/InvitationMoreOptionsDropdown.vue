<script setup lang="ts">
import { TrashIcon, ArrowPathIcon } from '@heroicons/vue/20/solid';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem } from '@/packages/ui/src';
import MoreActionsTrigger from '@/Components/Common/MoreActionsTrigger.vue';

const emit = defineEmits<{
    delete: [];
    resend: [];
}>();
</script>

<template>
    <DropdownMenu>
        <MoreActionsTrigger :label="'Actions for the invitation'" />
        <DropdownMenuContent class="min-w-[150px]" align="end">
            <DropdownMenuItem
                data-testid="invitation_delete"
                class="flex items-center space-x-3 cursor-pointer"
                @click="emit('resend')">
                <ArrowPathIcon class="w-5 text-icon-active" />
                <span>Resend Invitation</span>
            </DropdownMenuItem>
            <DropdownMenuItem
                data-testid="invitation_delete"
                class="flex items-center space-x-3 cursor-pointer text-destructive focus:text-destructive"
                @click="emit('delete')">
                <TrashIcon class="w-5" />
                <span>Delete</span>
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>
</template>

<style scoped></style>
