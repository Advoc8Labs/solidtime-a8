<script setup lang="ts">
import { ArchiveBoxIcon, PencilSquareIcon, TrashIcon } from '@heroicons/vue/20/solid';
import type { Client } from '@/packages/api/src';
import { canDeleteClients, canUpdateClients } from '@/utils/permissions';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem } from '@/packages/ui/src';
import MoreActionsTrigger from '@/Components/Common/MoreActionsTrigger.vue';

const emit = defineEmits<{
    delete: [];
    edit: [];
    archive: [];
}>();
const props = defineProps<{
    client: Client;
    /** A8: why the client can't be deleted (it has projects), shown on the disabled item */
    deleteBlockedReason?: string | null;
}>();
</script>

<template>
    <!-- A8: no "…" when none of its items is allowed -->
    <DropdownMenu v-if="canUpdateClients() || canDeleteClients()">
        <MoreActionsTrigger :label="'Actions for Client ' + props.client.name" />
        <DropdownMenuContent class="min-w-[150px] max-w-64" align="end">
            <DropdownMenuItem
                v-if="canUpdateClients()"
                :aria-label="'Edit Client ' + props.client.name"
                data-testid="client_edit"
                class="flex items-center space-x-3 cursor-pointer"
                @click="emit('edit')">
                <PencilSquareIcon class="w-5 text-icon-active" />
                <span>Edit</span>
            </DropdownMenuItem>
            <DropdownMenuItem
                v-if="canUpdateClients()"
                :aria-label="'Archive Client ' + props.client.name"
                class="flex items-center space-x-3 cursor-pointer"
                @click.prevent="emit('archive')">
                <ArchiveBoxIcon class="w-5 text-icon-active" />
                <span>{{ client.is_archived ? 'Unarchive' : 'Archive' }}</span>
            </DropdownMenuItem>
            <DropdownMenuItem
                v-if="canDeleteClients()"
                :aria-label="'Delete Client ' + props.client.name"
                data-testid="client_delete"
                :disabled="!!deleteBlockedReason"
                class="flex items-center space-x-3 cursor-pointer text-destructive focus:text-destructive"
                @click="emit('delete')">
                <TrashIcon class="w-5 shrink-0 self-start mt-0.5" />
                <span class="flex flex-col">
                    <span>Delete</span>
                    <span v-if="deleteBlockedReason" class="text-xs text-text-tertiary">
                        {{ deleteBlockedReason }}
                    </span>
                </span>
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>
</template>

<style scoped></style>
