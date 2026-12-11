<script setup lang="ts">
import { Button } from '@/packages/ui/src/Buttons';
import { Search } from '@lucide/vue';
import type { TeamUnassignedRole } from '@/packages/api/src';
import { formatHours, weekLabel } from '@/Components/Common/Resourcing/teamView';

const props = defineProps<{
    roles: TeamUnassignedRole[];
}>();

const emit = defineEmits<{
    findSomeone: [role: TeamUnassignedRole];
}>();

function totalSeconds(role: TeamUnassignedRole): number {
    return Object.values(role.weeks).reduce((sum, seconds) => sum + seconds, 0);
}

function weekSpan(role: TeamUnassignedRole): string {
    const weeks = Object.keys(role.weeks).sort();
    const first = weeks[0];
    const last = weeks[weeks.length - 1];
    if (!first || !last) {
        return '';
    }
    return first === last ? weekLabel(first) : `${weekLabel(first)} – ${weekLabel(last)}`;
}
</script>

<template>
    <section v-if="props.roles.length > 0" aria-labelledby="teamUnassignedRolesTitle">
        <h2 id="teamUnassignedRolesTitle" class="text-sm font-semibold text-text-primary mb-2">
            Unassigned roles
        </h2>
        <div class="flex gap-2 overflow-x-auto pb-1">
            <div
                v-for="role in props.roles"
                :key="role.allocation_id"
                class="shrink-0 w-60 rounded-lg border border-card-border bg-card-background px-3 py-2 space-y-1"
                data-testid="resourcing_unassigned_role">
                <div class="font-medium text-text-primary truncate">
                    {{ role.role_label ?? 'Role' }}
                </div>
                <div class="text-xs text-text-secondary truncate">{{ role.project_name }}</div>
                <div class="text-xs text-text-tertiary tabular-nums">
                    {{ formatHours(totalSeconds(role)) }} · {{ weekSpan(role) }}
                </div>
                <Button size="xs" variant="outline" class="mt-1" @click="emit('findSomeone', role)">
                    <Search class="size-3" />
                    Find someone
                </Button>
            </div>
        </div>
    </section>
</template>
