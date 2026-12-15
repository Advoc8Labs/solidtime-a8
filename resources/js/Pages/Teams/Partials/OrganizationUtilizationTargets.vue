<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import ActionSection from '@/Components/ActionSection.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import { Field, FieldContent, FieldDescription, FieldLabel } from '@/packages/ui/src/field';
import {
    Checkbox,
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/packages/ui/src';
import { PencilSquareIcon, TrashIcon } from '@heroicons/vue/16/solid';
import type { UtilizationTargetDefault, UtilizationTargetKind } from '@/packages/api/src';
import { employmentTypeOptions } from '@/Components/Common/Resourcing/memberResourcingForm';
import {
    groupTargetDefaults,
    isDuplicateTargetDefault,
    MAX_UTILIZATION_TARGET,
    parseTargetPercent,
    targetDefaultValueLabel,
    targetValueSuggestions,
    utilizationTargetKindOptions,
} from '@/Components/Common/Utilization/utilizationSettings';
import {
    useUtilizationDigestMutation,
    useUtilizationTargetDefaultMutations,
    useUtilizationTargetDefaultsQuery,
} from '@/utils/useUtilizationSettings';
import { useMembersQuery } from '@/utils/useMembersQuery';
import { useOrganizationStore } from '@/utils/useOrganization';
import { canUpdateOrganization, canViewMembers } from '@/utils/permissions';

const canEdit = canUpdateOrganization();

const { targetDefaults, isLoading } = useUtilizationTargetDefaultsQuery();
const { createTargetDefault, updateTargetDefault, deleteTargetDefault } =
    useUtilizationTargetDefaultMutations();

// Existing job titles and departments as suggestions for new defaults
const { members } = useMembersQuery({ enabled: () => canEdit && canViewMembers() });

const groups = computed(() => groupTargetDefaults(targetDefaults.value));

function suggestionsFor(kind: UtilizationTargetKind): string[] {
    if (kind === 'employment_type') {
        return [];
    }
    return targetValueSuggestions(members.value, kind, targetDefaults.value);
}

// Weekly utilization email
const { organization } = storeToRefs(useOrganizationStore());
const digestEnabled = ref(organization.value?.utilization_digest_enabled ?? false);
watch(
    () => organization.value?.utilization_digest_enabled,
    (value) => {
        digestEnabled.value = value ?? false;
    }
);
const digestMutation = useUtilizationDigestMutation();

async function setDigestEnabled(value: unknown) {
    const enabled = value === true;
    digestEnabled.value = enabled;
    try {
        await digestMutation.mutateAsync(enabled);
    } catch {
        // The notification store already shows the error, show the stored value again
        digestEnabled.value = organization.value?.utilization_digest_enabled ?? false;
    }
}

// Adding a default
const newKind = ref<UtilizationTargetKind>('job_title');
const newValue = ref('');
const newTarget = ref<number | string | null>(null);

watch(newKind, () => {
    newValue.value = '';
});

const newIsDuplicate = computed(() =>
    isDuplicateTargetDefault(targetDefaults.value, newKind.value, newValue.value)
);
const canAdd = computed(
    () =>
        newValue.value.trim() !== '' &&
        parseTargetPercent(newTarget.value) !== null &&
        !newIsDuplicate.value
);

async function addDefault() {
    const target = parseTargetPercent(newTarget.value);
    if (!canAdd.value || target === null) {
        return;
    }
    try {
        await createTargetDefault.mutateAsync({
            kind: newKind.value,
            value: newValue.value.trim(),
            target,
        });
        newValue.value = '';
        newTarget.value = null;
    } catch {
        // The notification store already shows the error (for example a duplicate value)
    }
}

// Editing a default inline
const editingId = ref<string | null>(null);
const editValue = ref('');
const editTarget = ref<number | string | null>(null);

function startEdit(targetDefault: UtilizationTargetDefault) {
    editingId.value = targetDefault.id;
    editValue.value = targetDefault.value;
    editTarget.value = targetDefault.target;
}

function cancelEdit() {
    editingId.value = null;
}

function canSaveEdit(targetDefault: UtilizationTargetDefault): boolean {
    return (
        editValue.value.trim() !== '' &&
        parseTargetPercent(editTarget.value) !== null &&
        !isDuplicateTargetDefault(
            targetDefaults.value,
            targetDefault.kind,
            editValue.value,
            targetDefault.id
        )
    );
}

async function saveEdit(targetDefault: UtilizationTargetDefault) {
    const target = parseTargetPercent(editTarget.value);
    if (!canSaveEdit(targetDefault) || target === null) {
        return;
    }
    try {
        await updateTargetDefault.mutateAsync({
            id: targetDefault.id,
            body: { value: editValue.value.trim(), target },
        });
        editingId.value = null;
    } catch {
        // The notification store already shows the error
    }
}

async function removeDefault(targetDefault: UtilizationTargetDefault) {
    try {
        await deleteTargetDefault.mutateAsync(targetDefault.id);
        if (editingId.value === targetDefault.id) {
            editingId.value = null;
        }
    } catch {
        // The notification store already shows the error
    }
}
</script>

<template>
    <ActionSection>
        <template #title>Utilization Targets</template>
        <template #description>
            Default billable utilization targets in % of available capacity. A member without an own
            target gets the default for their job title, else their department, else their
            employment type.
        </template>

        <template #content>
            <div class="space-y-6 text-sm" data-testid="utilization_targets_card">
                <Field orientation="horizontal">
                    <Checkbox
                        id="utilizationDigestEnabled"
                        :checked="digestEnabled"
                        :disabled="!canEdit || digestMutation.isPending.value"
                        @update:checked="setDigestEnabled" />
                    <FieldContent>
                        <FieldLabel for="utilizationDigestEnabled"
                            >Weekly utilization email</FieldLabel
                        >
                        <FieldDescription>
                            Mondays at 08:00 in the organization timezone ({{
                                organization?.timezone
                            }}) to owners and admins: last week's utilization against target, people
                            under target, the bench and contract caps.
                        </FieldDescription>
                        <!-- A8: the server's scheduler flag can turn the digest off for everyone. -->
                        <FieldDescription
                            v-if="organization?.utilization_digest_scheduled === false"
                            data-testid="utilization_digest_paused">
                            The weekly digest email is paused.
                        </FieldDescription>
                    </FieldContent>
                </Field>

                <div v-if="isLoading" class="flex justify-center py-3">
                    <LoadingSpinner />
                </div>
                <div v-for="group in groups" v-else :key="group.kind" class="space-y-2">
                    <h4 class="font-medium text-text-primary">{{ group.label }}</h4>
                    <div
                        class="rounded-lg border border-border-secondary divide-y divide-border-secondary">
                        <div v-if="group.items.length === 0" class="px-3 py-2.5 text-text-tertiary">
                            No defaults yet.
                        </div>
                        <div
                            v-for="targetDefault in group.items"
                            :key="targetDefault.id"
                            class="flex items-center justify-between gap-3 px-3 py-2"
                            data-testid="utilization_target_default_row">
                            <template v-if="editingId === targetDefault.id">
                                <div class="flex-1 min-w-0 grid grid-cols-[1fr_6rem] gap-2">
                                    <Select
                                        v-if="targetDefault.kind === 'employment_type'"
                                        v-model="editValue">
                                        <SelectTrigger
                                            :aria-label="`Employment type of ${targetDefaultValueLabel(targetDefault)}`">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem
                                                v-for="option in employmentTypeOptions"
                                                :key="option.value"
                                                :value="option.value"
                                                >{{ option.label }}</SelectItem
                                            >
                                        </SelectContent>
                                    </Select>
                                    <TextInput
                                        v-else
                                        v-model="editValue"
                                        :aria-label="`Name of ${targetDefault.value}`"
                                        maxlength="255"
                                        @keydown.enter="saveEdit(targetDefault)" />
                                    <TextInput
                                        v-model="editTarget"
                                        :aria-label="`Target of ${targetDefaultValueLabel(targetDefault)}`"
                                        type="number"
                                        min="0"
                                        :max="MAX_UTILIZATION_TARGET"
                                        step="1"
                                        @keydown.enter="saveEdit(targetDefault)" />
                                </div>
                                <div class="flex shrink-0 gap-2">
                                    <SecondaryButton size="small" @click="cancelEdit"
                                        >Cancel</SecondaryButton
                                    >
                                    <PrimaryButton
                                        type="button"
                                        size="small"
                                        :disabled="
                                            !canSaveEdit(targetDefault) ||
                                            updateTargetDefault.isPending.value
                                        "
                                        @click="saveEdit(targetDefault)"
                                        >Save target</PrimaryButton
                                    >
                                </div>
                            </template>
                            <template v-else>
                                <div class="min-w-0 flex gap-3">
                                    <span class="truncate text-text-primary">{{
                                        targetDefaultValueLabel(targetDefault)
                                    }}</span>
                                </div>
                                <div class="flex shrink-0 items-center gap-1">
                                    <span
                                        class="w-14 text-right tabular-nums text-text-primary"
                                        data-testid="utilization_target_default_value"
                                        >{{ targetDefault.target }}%</span
                                    >
                                    <template v-if="canEdit">
                                        <button
                                            type="button"
                                            class="rounded p-1.5 text-text-tertiary hover:text-text-primary hover:bg-black/5 dark:hover:bg-white/5 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                            :aria-label="`Edit target ${targetDefaultValueLabel(targetDefault)}`"
                                            @click="startEdit(targetDefault)">
                                            <PencilSquareIcon class="size-4" />
                                        </button>
                                        <button
                                            type="button"
                                            class="rounded p-1.5 text-text-tertiary hover:text-text-primary hover:bg-black/5 dark:hover:bg-white/5 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50"
                                            :aria-label="`Remove target ${targetDefaultValueLabel(targetDefault)}`"
                                            :disabled="deleteTargetDefault.isPending.value"
                                            @click="removeDefault(targetDefault)">
                                            <TrashIcon class="size-4" />
                                        </button>
                                    </template>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>

                <div
                    v-if="canEdit"
                    class="grid grid-cols-1 sm:grid-cols-[10rem_1fr_6rem_auto] gap-3 items-end">
                    <Field>
                        <FieldLabel for="newUtilizationTargetKind">Applies to</FieldLabel>
                        <Select v-model="newKind">
                            <SelectTrigger id="newUtilizationTargetKind">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="option in utilizationTargetKindOptions"
                                    :key="option.value"
                                    :value="option.value"
                                    >{{ option.label }}</SelectItem
                                >
                            </SelectContent>
                        </Select>
                    </Field>
                    <Field>
                        <FieldLabel for="newUtilizationTargetValue">{{
                            newKind === 'employment_type' ? 'Employment type' : 'Name'
                        }}</FieldLabel>
                        <Select v-if="newKind === 'employment_type'" v-model="newValue">
                            <SelectTrigger id="newUtilizationTargetValue">
                                <SelectValue placeholder="Choose a type" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="option in employmentTypeOptions"
                                    :key="option.value"
                                    :value="option.value"
                                    >{{ option.label }}</SelectItem
                                >
                            </SelectContent>
                        </Select>
                        <template v-else>
                            <TextInput
                                id="newUtilizationTargetValue"
                                v-model="newValue"
                                name="newUtilizationTargetValue"
                                maxlength="255"
                                list="newUtilizationTargetSuggestions"
                                autocomplete="off"
                                :placeholder="
                                    newKind === 'job_title' ? 'e.g. Designer' : 'e.g. Creative'
                                "
                                @keydown.enter="addDefault" />
                            <datalist id="newUtilizationTargetSuggestions">
                                <option
                                    v-for="suggestion in suggestionsFor(newKind)"
                                    :key="suggestion"
                                    :value="suggestion"></option>
                            </datalist>
                        </template>
                    </Field>
                    <Field>
                        <FieldLabel for="newUtilizationTargetPercent">Target (%)</FieldLabel>
                        <TextInput
                            id="newUtilizationTargetPercent"
                            v-model="newTarget"
                            name="newUtilizationTargetPercent"
                            type="number"
                            min="0"
                            :max="MAX_UTILIZATION_TARGET"
                            step="1"
                            placeholder="80"
                            @keydown.enter="addDefault" />
                    </Field>
                    <PrimaryButton
                        type="button"
                        :disabled="!canAdd || createTargetDefault.isPending.value"
                        @click="addDefault">
                        Add target
                    </PrimaryButton>
                </div>
                <p v-if="canEdit && newIsDuplicate" class="text-destructive">
                    There is already a target for this
                    {{ newKind === 'employment_type' ? 'type' : 'name' }}.
                </p>
                <p v-if="!canEdit" class="text-text-tertiary">
                    You can view these targets, changing them needs permission to update the
                    organization.
                </p>
            </div>
        </template>
    </ActionSection>
</template>
