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
import { getDayJsInstance } from '@/packages/ui/src/utils/time';

const open = defineModel<boolean>('open', { required: true });

const props = defineProps<{
    dates: string[];
    approverName: string | null;
}>();

const emit = defineEmits<{
    (e: 'confirm', message: string | null): void;
}>();

const dayjs = getDayJsInstance();
const message = ref('');

watch(open, (isOpen) => {
    if (isOpen) message.value = '';
});

const description = computed(() => {
    const days = props.dates.map((date) => dayjs(date).format('ddd D MMM')).join(', ');
    const who = props.approverName ?? 'An admin';
    return `${who} gets a request to reopen ${days}. Once reopened, you can edit and submit again.`;
});

function confirm() {
    const trimmed = message.value.trim();
    emit('confirm', trimmed === '' ? null : trimmed);
    open.value = false;
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Ask to reopen</DialogTitle>
                <DialogDescription>{{ description }}</DialogDescription>
            </DialogHeader>
            <TextareaInput
                v-model="message"
                data-testid="timesheet_reopen_message"
                :rows="3"
                placeholder="What do you need to change? (optional)" />
            <DialogFooter>
                <Button variant="outline" @click="open = false">Cancel</Button>
                <Button data-testid="timesheet_reopen_confirm" @click="confirm">
                    Send request
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
