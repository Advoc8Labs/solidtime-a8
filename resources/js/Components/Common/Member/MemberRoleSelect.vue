<script setup lang="ts">
import { computed } from 'vue';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/packages/ui/src';
import Hint from '@/packages/ui/src/tooltip/Hint.vue';
import type { Role } from '@/types/jetstream';
import { usePage } from '@inertiajs/vue3';
import { canTransferOwnership } from '@/utils/permissions';
import { memberRoleLockedReason, selectableMemberRoles } from './memberRoles';

const model = defineModel<string>({
    default: 'employee',
});

const props = defineProps<{
    /** A8: the member's saved role, to offer only the roles it can change to */
    currentRole?: string;
    id?: string;
}>();

const page = usePage<{
    availableRoles?: Role[];
}>();

const availableRoles = computed(() => page.props.availableRoles ?? []);

// A8: the backend rejects Placeholder and changes to the owner's role, so don't offer them
const roles = computed(() =>
    selectableMemberRoles(availableRoles.value, props.currentRole, canTransferOwnership())
);
const lockedReason = computed(() => memberRoleLockedReason(props.currentRole));

function getNameForKey(key: string | undefined) {
    const item = availableRoles.value.find((item) => item.key === key);
    if (item) {
        return item.name;
    }
    return '';
}
</script>

<template>
    <!-- A8: a locked role explains itself on hover and focus -->
    <div v-if="lockedReason !== null" class="[&>span]:flex [&>span]:w-full">
        <Hint :text="lockedReason" focusable>
            <Select v-model="model" disabled>
                <SelectTrigger :id="id" data-testid="member_role_select">
                    <SelectValue>{{ getNameForKey(model) }}</SelectValue>
                </SelectTrigger>
                <SelectContent />
            </Select>
        </Hint>
    </div>
    <Select v-else v-model="model">
        <SelectTrigger :id="id" data-testid="member_role_select">
            <SelectValue>{{ getNameForKey(model) }}</SelectValue>
        </SelectTrigger>
        <SelectContent>
            <SelectItem v-for="role in roles" :key="role.key" :value="role.key">
                {{ role.name }}
            </SelectItem>
        </SelectContent>
    </Select>
</template>
