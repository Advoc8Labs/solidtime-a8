<script setup lang="ts">
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import { ref } from 'vue';
import { api, type Member } from '@/packages/api/src';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import { useMutation, useQueryClient } from '@tanstack/vue-query';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useNotificationsStore } from '@/utils/notification';
import { isBillingActivated } from '@/utils/billing';

const { handleApiRequestNotifications } = useNotificationsStore();
const queryClient = useQueryClient();

const show = defineModel('show', { default: false });
const saving = ref(false);

const props = defineProps<{
    member: Member;
}>();

const turnToPlaceholderMutation = useMutation({
    mutationFn: async () => {
        const organizationId = getCurrentOrganizationId();
        if (organizationId === null) {
            throw new Error('No current organization id - create report');
        }
        return await api.makePlaceholder(undefined, {
            params: {
                organization: organizationId,
                member: props.member.id,
            },
        });
    },
});

async function submit() {
    saving.value = true;
    await handleApiRequestNotifications(
        () => turnToPlaceholderMutation.mutateAsync(),
        'Member deactivated.',
        'Could not deactivate the member.',
        () => {
            show.value = false;
            queryClient.invalidateQueries({ queryKey: ['members'] });
        }
    );
}
</script>

<template>
    <DialogModal closeable :show="show" @close="show = false">
        <template #title>
            <div class="flex space-x-2">
                <span>Deactivate member</span>
            </div>
        </template>

        <template #content>
            <!-- A8: one wording for deactivation; billing is only mentioned where billing exists. -->
            <div class="space-y-2">
                <p>
                    <strong>{{ member.name }}</strong> becomes inactive and can't sign in to this
                    organization. Their time entries are kept and stay in reports.
                    <template v-if="isBillingActivated()">
                        Inactive members aren't billed.</template
                    >
                </p>
                <p class="text-text-secondary">To restore access, use Invite on their row.</p>
            </div>
        </template>
        <template #footer>
            <SecondaryButton @click="show = false"> Cancel</SecondaryButton>

            <PrimaryButton
                class="ms-3"
                :class="{ 'opacity-25': saving }"
                :disabled="saving"
                @click="submit()">
                Deactivate
            </PrimaryButton>
        </template>
    </DialogModal>
</template>

<style scoped></style>
