<script setup lang="ts">
import { TrashIcon, PencilSquareIcon, ArchiveBoxIcon } from '@heroicons/vue/20/solid';
import type { Project } from '@/packages/api/src';
import { canDeleteProjects, canUpdateProjects } from '@/utils/permissions';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem } from '@/packages/ui/src';
import MoreActionsTrigger from '@/Components/Common/MoreActionsTrigger.vue';

const emit = defineEmits<{
    delete: [];
    edit: [];
    archive: [];
}>();
const props = defineProps<{
    project: Project;
    /** A8: why the project can't be deleted (it has time entries or tasks), shown on the disabled item */
    deleteBlockedReason?: string | null;
}>();
</script>

<template>
    <!-- A8: no "…" when none of its items is allowed -->
    <DropdownMenu v-if="canUpdateProjects() || canDeleteProjects()">
        <MoreActionsTrigger :label="'Actions for Project ' + props.project.name" />
        <DropdownMenuContent class="min-w-[150px] max-w-64" align="end">
            <DropdownMenuItem
                v-if="canUpdateProjects()"
                :aria-label="'Edit Project ' + props.project.name"
                data-testid="project_edit"
                class="flex items-center space-x-3 cursor-pointer"
                @click.prevent="emit('edit')">
                <PencilSquareIcon class="w-5 text-icon-active" />
                <span>Edit</span>
            </DropdownMenuItem>
            <DropdownMenuItem
                v-if="canUpdateProjects()"
                :aria-label="'Archive Project ' + props.project.name"
                class="flex items-center space-x-3 cursor-pointer"
                @click.prevent="emit('archive')">
                <ArchiveBoxIcon class="w-5 shrink-0 self-start mt-0.5 text-icon-active" />
                <span class="flex flex-col">
                    <span>{{ project.is_archived ? 'Unarchive' : 'Archive' }}</span>
                    <span v-if="!project.is_archived" class="text-xs text-text-tertiary">
                        Hide from time tracking. Hours stay in reports. Unarchive any time.
                    </span>
                </span>
            </DropdownMenuItem>
            <DropdownMenuItem
                v-if="canDeleteProjects()"
                :aria-label="'Delete Project ' + props.project.name"
                data-testid="project_delete"
                :disabled="!!deleteBlockedReason"
                class="flex items-center space-x-3 cursor-pointer text-destructive focus:text-destructive"
                @click.prevent="emit('delete')">
                <TrashIcon class="w-5 shrink-0 self-start mt-0.5" />
                <span class="flex flex-col">
                    <span>Delete</span>
                    <span
                        v-if="deleteBlockedReason"
                        class="text-xs text-text-tertiary"
                        data-testid="project_delete_blocked_reason">
                        {{ deleteBlockedReason }}
                    </span>
                </span>
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>
</template>

<style scoped></style>
