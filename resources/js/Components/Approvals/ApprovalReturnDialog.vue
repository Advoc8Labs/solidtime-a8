<script setup lang="ts">
import { ref, watch } from 'vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/packages/ui/src';
import { Button } from '@/packages/ui/src/Buttons';
import TextareaInput from '@/packages/ui/src/Input/TextareaInput.vue';

const open = defineModel<boolean>('open', { required: true });

const props = defineProps<{
    description: string;
}>();

const emit = defineEmits<{
    (e: 'confirm', comment: string | null): void;
}>();

const comment = ref('');

watch(open, (isOpen) => {
    if (isOpen) comment.value = '';
});

function confirm() {
    const trimmed = comment.value.trim();
    emit('confirm', trimmed === '' ? null : trimmed);
    open.value = false;
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Return timesheet</DialogTitle>
                <DialogDescription>{{ props.description }}</DialogDescription>
            </DialogHeader>
            <TextareaInput
                v-model="comment"
                data-testid="approval_return_comment"
                :rows="3"
                placeholder="What needs fixing? (optional, the person gets this by email)" />
            <DialogFooter>
                <Button variant="outline" @click="open = false">Cancel</Button>
                <Button
                    variant="destructive"
                    data-testid="approval_return_confirm"
                    @click="confirm">
                    Return
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
