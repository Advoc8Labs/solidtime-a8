<script setup lang="ts">
/**
 * A8: asks before an action that can't be undone (deleting several time entries, discarding the
 * running timer, disconnecting a calendar). Confirm is the destructive button; Cancel and Escape close.
 */
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '../dialog';
import { Button } from '../Buttons';

const open = defineModel<boolean>('open', { default: false });

const props = withDefaults(
    defineProps<{
        title: string;
        description?: string | null;
        confirmLabel?: string;
    }>(),
    { description: null, confirmLabel: 'Delete' }
);

const emit = defineEmits<{ confirm: [] }>();

function confirm() {
    open.value = false;
    emit('confirm');
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="p-5">
            <!-- DialogContent renders a portal, so the test id goes on an element inside it -->
            <div class="grid gap-4" data-testid="confirm_action_dialog">
                <DialogHeader>
                    <DialogTitle>{{ props.title }}</DialogTitle>
                    <DialogDescription v-if="props.description" class="text-sm text-text-secondary">
                        {{ props.description }}
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2">
                    <Button variant="outline" @click="open = false">Cancel</Button>
                    <Button variant="destructive" data-testid="confirm_action" @click="confirm">
                        {{ props.confirmLabel }}
                    </Button>
                </DialogFooter>
            </div>
        </DialogContent>
    </Dialog>
</template>
