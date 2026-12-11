<script setup lang="ts">
import { computed, ref } from 'vue';
import {
    ArrowLeftIcon,
    ArrowRightIcon,
    ArrowsRightLeftIcon,
    ArrowsPointingOutIcon,
    Bars3BottomLeftIcon,
    ChatBubbleBottomCenterTextIcon,
    ScissorsIcon,
    TrashIcon,
    UserPlusIcon,
    QuestionMarkCircleIcon,
} from '@heroicons/vue/20/solid';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/packages/ui/src';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import TextareaInput from '@/packages/ui/src/Input/TextareaInput.vue';
import { Field, FieldLabel } from '@/packages/ui/src/field';
import ResourcingDateInput from '@/Components/Common/Resourcing/ResourcingDateInput.vue';
import { useMembersQuery } from '@/utils/useMembersQuery';
import type { PlanLine } from '@/packages/api/src';
import { lineSpan, type PlanRowAction } from './planGrid';
import { lineName } from './useProjectPlan';

const props = defineProps<{
    line: PlanLine;
    /** Members that already have a line on this plan (split goes into their line). */
    plannedMemberIds: string[];
}>();

const emit = defineEmits<{
    action: [action: PlanRowAction];
}>();

type DialogKind = 'shift' | 'stretch' | 'split' | 'note';
const dialog = ref<DialogKind | null>(null);

const name = computed(() => lineName(props.line));
const isRoleLine = computed(() => props.line.member_id === null);

// Shift
const shiftWeeks = ref(1);
// Stretch
const stretchStartsOn = ref<string | null>(null);
const stretchEndsOn = ref<string | null>(null);
// Split
const splitPercent = ref(50);
const splitTarget = ref<'person' | 'role'>('person');
const splitMemberId = ref<string>('');
const splitRoleLabel = ref('');
// Note
const noteText = ref('');

const { members } = useMembersQuery({ enabled: () => dialog.value === 'split' });
const splitCandidates = computed(() =>
    members.value.filter((member) => member.id !== props.line.member_id)
);

function open(kind: DialogKind) {
    const span = lineSpan(props.line);
    if (kind === 'shift') shiftWeeks.value = 1;
    if (kind === 'stretch') {
        stretchStartsOn.value = span?.first ?? null;
        stretchEndsOn.value = span?.last ?? null;
    }
    if (kind === 'split') {
        splitPercent.value = 50;
        splitTarget.value = 'person';
        splitMemberId.value = '';
        splitRoleLabel.value = props.line.role_label ?? '';
    }
    if (kind === 'note') noteText.value = props.line.note ?? '';
    dialog.value = kind;
}

const canSubmit = computed(() => {
    switch (dialog.value) {
        case 'shift':
            return Number.isInteger(shiftWeeks.value) && shiftWeeks.value !== 0;
        case 'stretch':
            return (
                !!stretchEndsOn.value &&
                (!stretchStartsOn.value || stretchStartsOn.value <= stretchEndsOn.value)
            );
        case 'split':
            return (
                splitPercent.value >= 1 &&
                splitPercent.value <= 99 &&
                (splitTarget.value === 'person'
                    ? !!splitMemberId.value
                    : splitRoleLabel.value.trim() !== '')
            );
        default:
            return true;
    }
});

function submit() {
    if (!canSubmit.value) return;
    switch (dialog.value) {
        case 'shift':
            emit('action', { type: 'shift', weeks: shiftWeeks.value });
            break;
        case 'stretch':
            emit('action', {
                type: 'stretch',
                ends_on: stretchEndsOn.value!,
                starts_on: stretchStartsOn.value,
            });
            break;
        case 'split':
            emit('action', {
                type: 'split',
                percent: Math.round(splitPercent.value),
                member_id: splitTarget.value === 'person' ? splitMemberId.value : null,
                role_label: splitTarget.value === 'role' ? splitRoleLabel.value.trim() : null,
            });
            break;
        case 'note':
            emit('action', { type: 'note', note: noteText.value.trim() || null });
            break;
    }
    dialog.value = null;
}

const dialogTitle = computed(() => {
    switch (dialog.value) {
        case 'shift':
            return `Shift ${name.value}`;
        case 'stretch':
            return `Stretch ${name.value} to dates`;
        case 'split':
            return `Split ${name.value} with someone`;
        case 'note':
            return `Note for ${name.value}`;
        default:
            return '';
    }
});
</script>

<template>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <button
                type="button"
                class="focus-visible:outline-none rounded-full focus-visible:ring-2 focus-visible:ring-ring hover:bg-card-background text-text-secondary"
                :aria-label="'Actions for ' + name">
                <svg class="h-7 w-7 p-1 rounded-full" viewBox="0 0 24 24" aria-hidden="true">
                    <path
                        fill="none"
                        stroke="currentColor"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        stroke-width="1.5"
                        d="M12 5.92A.96.96 0 1 0 12 4a.96.96 0 0 0 0 1.92m0 7.04a.96.96 0 1 0 0-1.92a.96.96 0 0 0 0 1.92M12 20a.96.96 0 1 0 0-1.92a.96.96 0 0 0 0 1.92" />
                </svg>
            </button>
        </DropdownMenuTrigger>
        <DropdownMenuContent class="min-w-[220px]" align="end">
            <DropdownMenuItem
                class="flex items-center gap-3 cursor-pointer"
                @click="emit('action', { type: 'shift', weeks: -1 })">
                <ArrowLeftIcon class="w-4 text-icon-default" />
                <span>Shift 1 week earlier</span>
            </DropdownMenuItem>
            <DropdownMenuItem
                class="flex items-center gap-3 cursor-pointer"
                @click="emit('action', { type: 'shift', weeks: 1 })">
                <ArrowRightIcon class="w-4 text-icon-default" />
                <span>Shift 1 week later</span>
            </DropdownMenuItem>
            <DropdownMenuItem class="flex items-center gap-3 cursor-pointer" @click="open('shift')">
                <ArrowsRightLeftIcon class="w-4 text-icon-default" />
                <span>Shift by weeks…</span>
            </DropdownMenuItem>
            <DropdownMenuItem
                class="flex items-center gap-3 cursor-pointer"
                @click="open('stretch')">
                <ArrowsPointingOutIcon class="w-4 text-icon-default" />
                <span>Stretch to dates…</span>
            </DropdownMenuItem>
            <DropdownMenuItem
                class="flex items-center gap-3 cursor-pointer"
                @click="emit('action', { type: 'spread' })">
                <Bars3BottomLeftIcon class="w-4 text-icon-default" />
                <span>Spread evenly</span>
            </DropdownMenuItem>
            <DropdownMenuItem class="flex items-center gap-3 cursor-pointer" @click="open('split')">
                <ScissorsIcon class="w-4 text-icon-default" />
                <span>Split with someone…</span>
            </DropdownMenuItem>
            <DropdownMenuSeparator />
            <DropdownMenuItem
                class="flex items-center gap-3 cursor-pointer"
                @click="emit('action', { type: 'tentative', value: !line.is_tentative })">
                <QuestionMarkCircleIcon class="w-4 text-icon-default" />
                <span>{{ line.is_tentative ? 'Mark as firm' : 'Mark tentative' }}</span>
            </DropdownMenuItem>
            <DropdownMenuItem class="flex items-center gap-3 cursor-pointer" @click="open('note')">
                <ChatBubbleBottomCenterTextIcon class="w-4 text-icon-default" />
                <span>{{ line.note ? 'Edit note…' : 'Add note…' }}</span>
            </DropdownMenuItem>
            <DropdownMenuItem
                v-if="isRoleLine"
                class="flex items-center gap-3 cursor-pointer"
                @click="emit('action', { type: 'assign' })">
                <UserPlusIcon class="w-4 text-icon-default" />
                <span>Assign person…</span>
            </DropdownMenuItem>
            <DropdownMenuSeparator />
            <DropdownMenuItem
                class="flex items-center gap-3 cursor-pointer text-red-500"
                :aria-label="'Remove ' + name + ' from the plan'"
                @click="emit('action', { type: 'remove' })">
                <TrashIcon class="w-4" />
                <span>Remove from plan</span>
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>

    <DialogModal closeable :show="dialog !== null" @close="dialog = null" @submit="submit">
        <template #title>{{ dialogTitle }}</template>
        <template #content>
            <div v-if="dialog === 'shift'" class="space-y-2">
                <Field>
                    <FieldLabel for="planShiftWeeks">Weeks (negative moves earlier)</FieldLabel>
                    <TextInput
                        id="planShiftWeeks"
                        v-model.number="shiftWeeks"
                        type="number"
                        min="-520"
                        max="520"
                        class="w-32" />
                </Field>
                <p class="text-xs text-text-tertiary">The total stays the same.</p>
            </div>
            <div v-else-if="dialog === 'stretch'" class="space-y-3">
                <div class="grid grid-cols-2 gap-3">
                    <Field>
                        <FieldLabel for="planStretchFrom">From</FieldLabel>
                        <ResourcingDateInput
                            id="planStretchFrom"
                            v-model="stretchStartsOn"
                            clearable
                            placeholder="First planned week" />
                    </Field>
                    <Field>
                        <FieldLabel for="planStretchTo">To</FieldLabel>
                        <ResourcingDateInput id="planStretchTo" v-model="stretchEndsOn" />
                    </Field>
                </div>
                <p class="text-xs text-text-tertiary">
                    The total is spread evenly over the new dates.
                </p>
            </div>
            <div v-else-if="dialog === 'split'" class="space-y-3">
                <Field>
                    <FieldLabel for="planSplitPercent">Percent to move</FieldLabel>
                    <TextInput
                        id="planSplitPercent"
                        v-model.number="splitPercent"
                        type="number"
                        min="1"
                        max="99"
                        class="w-32" />
                </Field>
                <Field>
                    <FieldLabel for="planSplitTarget">Move to</FieldLabel>
                    <Select v-model="splitTarget">
                        <SelectTrigger id="planSplitTarget">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="person">A person</SelectItem>
                            <SelectItem value="role">A role (not yet assigned)</SelectItem>
                        </SelectContent>
                    </Select>
                </Field>
                <Field v-if="splitTarget === 'person'">
                    <FieldLabel for="planSplitMember">Person</FieldLabel>
                    <Select v-model="splitMemberId">
                        <SelectTrigger id="planSplitMember">
                            <SelectValue placeholder="Pick a person" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="member in splitCandidates"
                                :key="member.id"
                                :value="member.id">
                                {{ member.name
                                }}{{ plannedMemberIds.includes(member.id) ? ' (on the plan)' : '' }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </Field>
                <Field v-else>
                    <FieldLabel for="planSplitRole">Role</FieldLabel>
                    <TextInput id="planSplitRole" v-model="splitRoleLabel" placeholder="Designer" />
                </Field>
                <p class="text-xs text-text-tertiary">
                    That share of every week moves to the other line. Someone already on the plan
                    gets it added to their line.
                </p>
            </div>
            <div v-else-if="dialog === 'note'">
                <Field>
                    <FieldLabel for="planNote">Note</FieldLabel>
                    <TextareaInput id="planNote" v-model="noteText" />
                </Field>
            </div>
        </template>
        <template #footer>
            <SecondaryButton @click="dialog = null">Cancel</SecondaryButton>
            <PrimaryButton class="ms-3" :disabled="!canSubmit" @click="submit">
                {{ dialog === 'note' ? 'Save note' : 'Apply' }}
            </PrimaryButton>
        </template>
    </DialogModal>
</template>
