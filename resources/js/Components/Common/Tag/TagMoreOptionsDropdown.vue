<script setup lang="ts">
import { TrashIcon, PencilSquareIcon } from '@heroicons/vue/20/solid';
import { canDeleteTags, canUpdateTags } from '@/utils/permissions';
import type { Tag } from '@/packages/api/src';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem } from '@/packages/ui/src';
import MoreActionsTrigger from '@/Components/Common/MoreActionsTrigger.vue';

const emit = defineEmits<{
    edit: [];
    delete: [];
}>();
const props = defineProps<{
    tag: Tag;
}>();
</script>

<template>
    <!-- A8: no "…" when none of its items is allowed -->
    <DropdownMenu v-if="canUpdateTags() || canDeleteTags()">
        <MoreActionsTrigger :label="'Actions for Tag ' + props.tag.name" />
        <DropdownMenuContent class="min-w-[150px]" align="end">
            <DropdownMenuItem
                v-if="canUpdateTags()"
                :aria-label="'Edit Tag ' + props.tag.name"
                data-testid="tag_edit"
                class="flex items-center space-x-3 cursor-pointer"
                @click="emit('edit')">
                <PencilSquareIcon class="w-5 text-icon-active" />
                <span>Edit</span>
            </DropdownMenuItem>
            <DropdownMenuItem
                v-if="canDeleteTags()"
                :aria-label="'Delete Tag ' + props.tag.name"
                data-testid="tag_delete"
                class="flex items-center space-x-3 cursor-pointer text-destructive focus:text-destructive"
                @click="emit('delete')">
                <TrashIcon class="w-5" />
                <span>Delete</span>
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>
</template>

<style scoped></style>
