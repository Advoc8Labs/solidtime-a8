<script setup lang="ts">
import { computed, ref, watch } from 'vue';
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
import Hint from '@/packages/ui/src/tooltip/Hint.vue';

const open = defineModel<boolean>('open', { required: true });

const props = withDefaults(
    defineProps<{
        description: string;
        /** Name of the person whose days are returned or reopened */
        name: string;
        mode?: 'return' | 'reopen';
    }>(),
    { mode: 'return' }
);

const emit = defineEmits<{
    (e: 'confirm', comment: string | null): void;
}>();

const comment = ref('');

watch(open, (isOpen) => {
    if (isOpen) comment.value = '';
});

// A8: returning needs a comment (the API requires it too), so the person knows what to fix;
// reopening keeps it optional
const commentRequired = computed(() => props.mode === 'return');
const canConfirm = computed(() => !commentRequired.value || comment.value.trim() !== '');

function confirm() {
    if (!canConfirm.value) return;
    const trimmed = comment.value.trim();
    emit('confirm', trimmed === '' ? null : trimmed);
    open.value = false;
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{
                    props.mode === 'reopen' ? 'Reopen timesheet' : 'Return timesheet'
                }}</DialogTitle>
                <DialogDescription>{{ props.description }}</DialogDescription>
            </DialogHeader>
            <TextareaInput
                v-model="comment"
                data-testid="approval_return_comment"
                :rows="3"
                :aria-label="props.mode === 'reopen' ? 'Comment (optional)' : 'What needs fixing'"
                :required="commentRequired"
                :placeholder="
                    props.mode === 'reopen'
                        ? `Why is it reopened? (optional, ${props.name} gets this by email)`
                        : `What needs fixing? ${props.name} gets this by email.`
                " />
            <DialogFooter>
                <Button variant="outline" @click="open = false">Cancel</Button>
                <Button
                    v-if="props.mode === 'reopen'"
                    data-testid="approval_return_confirm"
                    @click="confirm">
                    Reopen
                </Button>
                <Hint
                    v-else
                    :text="
                        canConfirm
                            ? null
                            : `Add a comment first: ${props.name} needs to know what to fix.`
                    "
                    :focusable="!canConfirm">
                    <Button
                        variant="destructive"
                        data-testid="approval_return_confirm"
                        :disabled="!canConfirm"
                        @click="confirm">
                        Return to {{ props.name }}
                    </Button>
                </Hint>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
