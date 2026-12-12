<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ArrowUpTrayIcon, ExclamationTriangleIcon } from '@heroicons/vue/20/solid';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import TextareaInput from '@/packages/ui/src/Input/TextareaInput.vue';
import { Field, FieldLabel } from '@/packages/ui/src/field';
import ResourcingDateInput from '@/Components/Common/Resourcing/ResourcingDateInput.vue';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import { useMembersQuery } from '@/utils/useMembersQuery';
import { useNotificationsStore } from '@/utils/notification';
import type {
    PlanImportDateFormat,
    PlanImportMode,
    PlanImportPreview,
    PlanProject,
} from '@/packages/api/src';
import { formatHours } from './planGrid';
import {
    MAX_IMPORT_BYTES,
    commitRows,
    defaultFirstWeek,
    importTotalSeconds,
    initialMapping,
    isImportableFile,
    mappingToValue,
    memberOptionsFor,
    membersWithSeveralRows,
    needsAttention,
    valueToMapping,
    weekRange,
    weeksWithHours,
    type ImportRowMapping,
} from './planImport';
import { usePlanImport } from './usePlanImport';

const props = defineProps<{
    project: PlanProject;
    /** Whether the plan already has lines (then the add/replace choice is shown). */
    hasLines: boolean;
}>();

const show = defineModel<boolean>('show', { default: false });

const dayjs = getDayJsInstance();
const { addNotification } = useNotificationsStore();
const planImport = usePlanImport();

type Step = 'source' | 'review';
const step = ref<Step>('source');
const file = ref<File | null>(null);
const csvText = ref('');
const dateFormat = ref<PlanImportDateFormat>('mdy');
const firstWeek = ref<string | null>(null);
const importMode = ref<PlanImportMode>('add');
const busy = ref(false);
const preview = ref<PlanImportPreview | null>(null);
const mappings = ref<ImportRowMapping[]>([]);
const fileError = ref<string | null>(null);

watch(show, (open) => {
    if (!open) return;
    step.value = 'source';
    file.value = null;
    csvText.value = '';
    dateFormat.value = 'mdy';
    firstWeek.value = defaultFirstWeek(props.project.starts_on, dayjs().format('YYYY-MM-DD'));
    importMode.value = 'add';
    busy.value = false;
    preview.value = null;
    mappings.value = [];
    fileError.value = null;
});

const { members } = useMembersQuery({ enabled: () => show.value });

function onFileSelected(event: Event) {
    const input = event.target as HTMLInputElement;
    const selected = input.files?.[0] ?? null;
    input.value = '';
    fileError.value = null;
    if (!selected) return;
    if (!isImportableFile(selected.name)) {
        fileError.value = 'Pick a .csv or .xlsx file.';
        return;
    }
    if (selected.size > MAX_IMPORT_BYTES) {
        fileError.value = 'The file is larger than 5 MB.';
        return;
    }
    file.value = selected;
    csvText.value = '';
}

const csvTooLarge = computed(() => new Blob([csvText.value]).size > MAX_IMPORT_BYTES);
const canPreview = computed(
    () => !busy.value && !csvTooLarge.value && (file.value !== null || csvText.value.trim() !== '')
);

async function loadPreview() {
    if (!canPreview.value) return;
    busy.value = true;
    try {
        const result = await planImport.preview(props.project.id, {
            file: file.value,
            csv: csvText.value,
            dateFormat: dateFormat.value,
            firstWeek: firstWeek.value,
        });
        preview.value = result;
        mappings.value = result.rows.map(initialMapping);
        step.value = 'review';
    } catch {
        // The notification already says what went wrong
    } finally {
        busy.value = false;
    }
}

const rows = computed(() => preview.value?.rows ?? []);
const range = computed(() => weekRange(weeksWithHours(rows.value)));
const totalSeconds = computed(() => importTotalSeconds(rows.value, mappings.value));
const committedRows = computed(() => commitRows(rows.value, mappings.value));
const repeatedMembers = computed(() => membersWithSeveralRows(mappings.value));
const attentionCount = computed(
    () =>
        rows.value.filter(
            (row, index) => needsAttention(row) && mappings.value[index]?.kind !== 'member'
        ).length
);

function setMapping(index: number, value: string) {
    const row = rows.value[index];
    if (!row) return;
    const next = [...mappings.value];
    next[index] = valueToMapping(value, row);
    mappings.value = next;
}

function isRepeatedMember(index: number): boolean {
    const mapping = mappings.value[index];
    return mapping?.kind === 'member' && repeatedMembers.value.has(mapping.memberId);
}

function rowClass(index: number): string {
    const row = rows.value[index];
    if (!row || mappings.value[index]?.kind === 'skip') return 'opacity-50';
    if (needsAttention(row) && mappings.value[index]?.kind !== 'member') {
        return row.match.status === 'ambiguous' ? 'bg-yellow-500/10' : 'bg-orange-500/10';
    }
    return '';
}

function matchLabel(index: number): string {
    const row = rows.value[index];
    if (!row) return '';
    switch (row.match.status) {
        case 'matched':
            return row.match.matched_by === 'job_title'
                ? 'matched by job title'
                : row.match.matched_by === 'first_name'
                  ? 'matched by first name'
                  : '';
        case 'ambiguous':
            return `${row.match.candidates.length} people match`;
        default:
            return 'no one matches';
    }
}

function formatDay(date: string, withYear = false): string {
    return dayjs(date).format(withYear ? 'D MMM YYYY' : 'D MMM');
}

async function commit() {
    if (busy.value || committedRows.value.length === 0) return;
    busy.value = true;
    try {
        const lineCount = await planImport.commit(props.project.id, {
            rows: committedRows.value,
            mode: importMode.value,
        });
        addNotification(
            'success',
            `Imported ${committedRows.value.length} row${committedRows.value.length === 1 ? '' : 's'}`,
            `The plan has ${lineCount} line${lineCount === 1 ? '' : 's'} now.`
        );
        show.value = false;
    } catch {
        // The notification already says what went wrong
    } finally {
        busy.value = false;
    }
}

function submit() {
    if (step.value === 'source') {
        loadPreview();
    } else {
        commit();
    }
}
</script>

<template>
    <DialogModal closeable max-width="4xl" :show="show" @close="show = false" @submit="submit">
        <template #title>Import the estimate sheet</template>
        <template #content>
            <div class="space-y-4" data-testid="plan_import_modal">
                <template v-if="step === 'source'">
                    <p class="text-sm text-text-secondary">
                        Open the estimate on the "People Time - Hours Calculator" tab and, in Google
                        Sheets, choose
                        <span class="font-medium text-text-primary"
                            >File → Download → Comma-separated values (.csv)</span
                        >, or download the whole workbook as Excel (.xlsx). The calculator layout is
                        read as it is: the Weekly HRS of every person, onsite days converted to
                        hours, subtotals skipped. Other sheets need a header row with a
                        <span class="font-medium text-text-primary">Person</span>,
                        <span class="font-medium text-text-primary">Name</span>,
                        <span class="font-medium text-text-primary">Role</span> or
                        <span class="font-medium text-text-primary">Who</span> column, then one
                        column per week (a date like 2027-01-04, 1/4/2027 or Jan 4, or W1, W2, …).
                        Total and rate columns are ignored.
                    </p>
                    <label
                        class="flex flex-col items-center justify-center gap-1 rounded-lg border border-dashed border-border-secondary bg-card-background-active px-4 py-5 text-center cursor-pointer hover:border-text-quaternary">
                        <ArrowUpTrayIcon class="h-5 w-5 text-text-secondary" />
                        <span class="text-sm font-semibold text-text-primary">
                            {{ file ? file.name : 'Choose a CSV or XLSX file' }}
                        </span>
                        <span class="text-xs text-text-secondary">Up to 5 MB</span>
                        <input
                            type="file"
                            class="sr-only"
                            accept=".csv,.tsv,.txt,.xlsx,text/csv"
                            data-testid="plan_import_file"
                            @change="onFileSelected" />
                    </label>
                    <p v-if="fileError" class="text-sm text-red-500">{{ fileError }}</p>
                    <Field v-if="!file">
                        <FieldLabel for="planImportCsv">Or paste the CSV</FieldLabel>
                        <TextareaInput
                            id="planImportCsv"
                            v-model="csvText"
                            :rows="5"
                            class="font-mono text-xs"
                            placeholder="Person,1/4/2027,1/11/2027,Total&#10;Anna Berg,8,8,16" />
                    </Field>
                    <p v-if="csvTooLarge" class="text-sm text-red-500">
                        The pasted text is larger than 5 MB.
                    </p>
                    <div class="grid grid-cols-2 gap-3">
                        <Field>
                            <FieldLabel for="planImportDateFormat">Dates like 4/1/2027</FieldLabel>
                            <select
                                id="planImportDateFormat"
                                v-model="dateFormat"
                                class="h-9 rounded-md border-input-border bg-input-background text-sm text-text-primary">
                                <option value="mdy">Month/day/year (Jan 4)</option>
                                <option value="dmy">Day/month/year (4 Jan)</option>
                            </select>
                        </Field>
                        <Field>
                            <FieldLabel for="planImportFirstWeek">Week of W1</FieldLabel>
                            <ResourcingDateInput id="planImportFirstWeek" v-model="firstWeek" />
                        </Field>
                    </div>
                    <p class="text-xs text-text-tertiary">
                        “Week of W1” is only used for columns named W1, W2, …, and to pick the year
                        of dates without one.
                    </p>
                </template>

                <template v-else-if="preview">
                    <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
                        <span class="text-text-primary font-medium">
                            {{ committedRows.length }} of {{ rows.length }} row{{
                                rows.length === 1 ? '' : 's'
                            }}
                            · {{ formatHours(totalSeconds) || '0' }} h
                        </span>
                        <span v-if="range" class="text-text-secondary">
                            {{ formatDay(range.from) }} – {{ formatDay(range.to, true) }} ({{
                                range.count
                            }}
                            week{{ range.count === 1 ? '' : 's' }})
                        </span>
                        <span
                            v-if="attentionCount > 0"
                            class="text-orange-500"
                            data-testid="plan_import_attention">
                            {{ attentionCount }} name{{ attentionCount === 1 ? '' : 's' }} to check
                        </span>
                    </div>

                    <div
                        v-if="preview.errors.length > 0"
                        class="rounded-lg border border-yellow-600/40 bg-yellow-500/5 px-3 py-2 text-sm"
                        data-testid="plan_import_errors">
                        <div class="flex items-center gap-1.5 font-medium text-text-primary">
                            <ExclamationTriangleIcon class="w-4 text-yellow-600" />
                            {{ preview.errors.length }} problem{{
                                preview.errors.length === 1 ? '' : 's'
                            }}
                            in the sheet
                        </div>
                        <ul
                            class="mt-1 max-h-28 overflow-y-auto space-y-0.5 text-xs text-text-secondary">
                            <li v-for="(error, index) in preview.errors" :key="index">
                                <span v-if="error.row" class="tabular-nums"
                                    >Row {{ error.row }}: </span
                                >{{ error.message }}
                            </li>
                        </ul>
                    </div>

                    <p v-if="rows.length === 0" class="text-sm text-text-secondary">
                        No rows with hours were found. Check the problems above, the date format and
                        the week of W1, then go back and try again.
                    </p>
                    <div
                        v-else
                        class="max-h-80 overflow-y-auto rounded-lg border border-card-border">
                        <table class="w-full text-sm" data-testid="plan_import_rows">
                            <thead
                                class="sticky top-0 bg-card-background text-left text-xs text-text-secondary">
                                <tr>
                                    <th class="px-3 py-2 font-medium w-12">Row</th>
                                    <th class="px-3 py-2 font-medium">In the sheet</th>
                                    <th class="px-3 py-2 font-medium">Goes to</th>
                                    <th class="px-3 py-2 font-medium text-right">Hours</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-card-background-separator">
                                <tr
                                    v-for="(row, index) in rows"
                                    :key="row.row"
                                    :class="rowClass(index)">
                                    <td class="px-3 py-1.5 tabular-nums text-text-tertiary">
                                        {{ row.row }}
                                    </td>
                                    <td class="px-3 py-1.5">
                                        <span class="text-text-primary">{{ row.name }}</span>
                                        <span
                                            v-if="row.role && row.role !== row.name"
                                            class="text-text-tertiary">
                                            · {{ row.role }}</span
                                        >
                                        <span
                                            v-if="matchLabel(index)"
                                            class="block text-xs"
                                            :class="
                                                row.match.status === 'matched'
                                                    ? 'text-text-tertiary'
                                                    : 'text-orange-500'
                                            "
                                            >{{ matchLabel(index) }}</span
                                        >
                                    </td>
                                    <td class="px-3 py-1.5">
                                        <select
                                            :value="mappingToValue(mappings[index]!)"
                                            class="h-8 w-full rounded-md border-input-border bg-input-background text-sm text-text-primary"
                                            :aria-label="`Who ${row.name} is`"
                                            @change="
                                                setMapping(
                                                    index,
                                                    ($event.target as HTMLSelectElement).value
                                                )
                                            ">
                                            <option value="role">
                                                Role only: {{ row.role_label || row.name }}
                                            </option>
                                            <option value="skip">Don't import</option>
                                            <option
                                                v-for="member in memberOptionsFor(row, members)"
                                                :key="member.id"
                                                :value="`member:${member.id}`">
                                                {{ member.name
                                                }}{{
                                                    member.job_title ? ` · ${member.job_title}` : ''
                                                }}
                                            </option>
                                        </select>
                                        <span
                                            v-if="isRepeatedMember(index)"
                                            class="block text-xs text-text-tertiary">
                                            Several rows: their hours are added up
                                        </span>
                                    </td>
                                    <td class="px-3 py-1.5 text-right tabular-nums">
                                        {{ formatHours(row.total_seconds) }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <Field v-if="hasLines && rows.length > 0">
                        <FieldLabel for="planImportMode">People already on the plan</FieldLabel>
                        <select
                            id="planImportMode"
                            v-model="importMode"
                            class="h-9 rounded-md border-input-border bg-input-background text-sm text-text-primary">
                            <option value="add">Add the sheet's hours to their hours</option>
                            <option value="replace">Replace their hours with the sheet's</option>
                        </select>
                    </Field>
                </template>
            </div>
        </template>
        <template #footer>
            <SecondaryButton v-if="step === 'review'" @click="step = 'source'"
                >Back</SecondaryButton
            >
            <SecondaryButton v-else @click="show = false">Cancel</SecondaryButton>
            <PrimaryButton
                v-if="step === 'source'"
                class="ms-3"
                :disabled="!canPreview"
                data-testid="plan_import_preview"
                @click="loadPreview">
                {{ busy ? 'Reading…' : 'Preview' }}
            </PrimaryButton>
            <PrimaryButton
                v-else
                class="ms-3"
                :disabled="busy || committedRows.length === 0"
                data-testid="plan_import_commit"
                @click="commit">
                {{
                    busy
                        ? 'Importing…'
                        : `Import ${committedRows.length} row${committedRows.length === 1 ? '' : 's'}`
                }}
            </PrimaryButton>
        </template>
    </DialogModal>
</template>
