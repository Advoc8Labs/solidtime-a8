<script setup lang="ts">
import { computed } from 'vue';
import { storeToRefs } from 'pinia';
import { useStorage } from '@vueuse/core';
import { Link } from '@inertiajs/vue3';
import { CheckCircleIcon, XMarkIcon } from '@heroicons/vue/20/solid';
import { useClientsQuery } from '@/utils/useClientsQuery';
import { useProjectsQuery } from '@/utils/useProjectsQuery';
import { useMembersQuery } from '@/utils/useMembersQuery';
import { useOrganizationStore } from '@/utils/useOrganization';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { canCreateInvitations, canUpdateOrganization } from '@/utils/permissions';
import {
    setupChecklistDismissedKey,
    setupChecklistSteps,
    type SetupStepId,
} from '@/Components/Common/Organization/setupChecklist';

// A8: a short setup list for admins and owners on the dashboard. It hides once every step is done
// or the admin dismisses it (remembered per organization in this browser).
const isAdmin = canUpdateOrganization() && canCreateInvitations();

const { clients, isSuccess: clientsLoaded } = useClientsQuery();
const { projects, isSuccess: projectsLoaded } = useProjectsQuery();
const { members, isSuccess: membersLoaded } = useMembersQuery({ enabled: () => isAdmin });
const { organization } = storeToRefs(useOrganizationStore());

const dismissed = useStorage(
    setupChecklistDismissedKey(getCurrentOrganizationId() ?? 'none'),
    false
);

const steps = computed(() =>
    setupChecklistSteps({
        clientCount: clients.value.length,
        projects: projects.value,
        members: members.value,
        organizationBillableRate: organization.value?.billable_rate ?? null,
    })
);
const doneCount = computed(() => steps.value.filter((step) => step.done).length);

const visible = computed(
    () =>
        isAdmin &&
        !dismissed.value &&
        clientsLoaded.value &&
        projectsLoaded.value &&
        membersLoaded.value &&
        doneCount.value < steps.value.length
);

function stepHref(id: SetupStepId): string {
    switch (id) {
        case 'client':
            return route('clients');
        case 'project':
            return route('projects');
        case 'people':
            return route('members');
        case 'rates':
            return route('members');
    }
}
</script>

<template>
    <section
        v-if="visible"
        aria-labelledby="setup_checklist_title"
        class="rounded-lg bg-card-background border border-card-border px-4 py-3"
        data-testid="setup_checklist">
        <div class="flex items-start gap-3">
            <div class="flex-1">
                <h2 id="setup_checklist_title" class="text-sm font-semibold text-text-primary">
                    Set up your organization
                </h2>
                <p class="text-xs text-text-secondary">
                    {{ doneCount }} of {{ steps.length }} done.
                </p>
            </div>
            <button
                type="button"
                aria-label="Dismiss setup checklist"
                class="shrink-0 rounded text-text-tertiary hover:text-text-secondary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                @click="dismissed = true">
                <XMarkIcon class="w-4" aria-hidden="true" />
            </button>
        </div>
        <ol class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
            <li
                v-for="step in steps"
                :key="step.id"
                :data-testid="'setup_step_' + step.id"
                :data-done="step.done">
                <Link
                    :href="stepHref(step.id)"
                    class="flex h-full items-start gap-2 rounded-md border border-border-secondary px-3 py-2 text-sm hover:bg-tertiary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                    <CheckCircleIcon
                        v-if="step.done"
                        class="w-4 mt-0.5 shrink-0 text-accent-500"
                        aria-hidden="true" />
                    <span
                        v-else
                        class="w-4 h-4 mt-0.5 shrink-0 rounded-full border border-border-secondary"
                        aria-hidden="true"></span>
                    <span>
                        <span
                            class="block font-medium"
                            :class="
                                step.done ? 'text-text-tertiary line-through' : 'text-text-primary'
                            ">
                            {{ step.title }}
                            <span class="sr-only">{{ step.done ? '(done)' : '(to do)' }}</span>
                        </span>
                        <span class="block text-xs text-text-secondary">{{
                            step.description
                        }}</span>
                    </span>
                </Link>
            </li>
        </ol>
    </section>
</template>
