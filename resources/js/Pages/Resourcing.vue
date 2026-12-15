<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { CalendarRange, ChevronLeft, ChevronRight, Search, X } from '@lucide/vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import MainContainer from '@/packages/ui/src/MainContainer.vue';
import PageTitle from '@/Components/Common/PageTitle.vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import { Button } from '@/packages/ui/src/Buttons';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/packages/ui/src/select';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import Hint from '@/packages/ui/src/tooltip/Hint.vue';
import InfoTip from '@/packages/ui/src/tooltip/InfoTip.vue';
import ResourcingDateInput from '@/Components/Common/Resourcing/ResourcingDateInput.vue';
import TeamTable from '@/Components/Common/Resourcing/TeamTable.vue';
import TeamBookModal from '@/Components/Common/Resourcing/TeamBookModal.vue';
import TeamUnassignedRoles from '@/Components/Common/Resourcing/TeamUnassignedRoles.vue';
import { employmentTypeOptions } from '@/Components/Common/Resourcing/memberResourcingForm';
import {
    addWeeks,
    buildTeamQuery,
    defaultRange,
    departmentsOf,
    hoursToSeconds,
    isSearchActive,
    localDateString,
    normalizeRange,
    orderPeople,
    pageRange,
    parseUrlSearch,
    weekCount,
    weekLabel,
    type TeamFilters,
    type WeekRange,
} from '@/Components/Common/Resourcing/teamView';
import { useResourcingTeamQuery } from '@/utils/useResourcingTeam';
import { useMembersQuery } from '@/utils/useMembersQuery';
import {
    canPlanResourcing,
    canViewAllResourcing,
    canViewAllUtilization,
    canViewMembers,
} from '@/utils/permissions';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { AMBER_POINTS } from '@/Components/Common/Resourcing/utilizationReport';
import { useUtilizationMonthQuery } from '@/utils/useUtilization';
import { flagsByMember } from '@/Components/Common/Resourcing/utilizationFlags';
import { getLocalizedDayJs } from '@/packages/ui/src/utils/time';
import type { MemberEmploymentType, TeamPerson, TeamUnassignedRole } from '@/packages/api/src';

const ALL = 'all';

// The search can be pre-filled from the URL, e.g. by the Plan tab's "Find someone":
// /resourcing?role=Designer&hours=15&from=2027-01-04&to=2027-02-01 (mine=true|false is optional)
const urlSearch = parseUrlSearch(typeof window !== 'undefined' ? window.location.search : '');
const urlHasSearch =
    urlSearch.role !== '' ||
    urlSearch.hoursPerWeek !== null ||
    urlSearch.from !== null ||
    urlSearch.to !== null;

const today = localDateString(new Date());
const range = ref<WeekRange>(
    urlSearch.from !== null
        ? normalizeRange(urlSearch.from, urlSearch.to)
        : urlSearch.to !== null
          ? normalizeRange(today, urlSearch.to)
          : defaultRange(today)
);

// Filters exclude people. A8: "Only people on my projects" is off by default for people who can see the whole
// team (resourcing:view:all or utilization:view:all), on for the others, and off when the page is opened with a search.
const canSeeWholeTeam = canViewAllResourcing() || canViewAllUtilization();
const filters = reactive<TeamFilters>({
    mine: urlSearch.mine ?? (!urlHasSearch && !canSeeWholeTeam),
    placeholders: true,
    type: null,
    department: null,
});

// The "Find someone" bar: edited in `searchForm`, applied with Search
const searchForm = reactive({
    role: urlSearch.role,
    hours: urlSearch.hoursPerWeek !== null ? String(urlSearch.hoursPerWeek) : '',
    from: urlSearch.from ?? (urlHasSearch ? range.value.from : null),
    to: urlSearch.to ?? (urlHasSearch ? range.value.to : null),
});
const appliedSearch = ref({
    role: urlSearch.role,
    hoursPerWeek: urlSearch.hoursPerWeek,
});
const searchActive = computed(() => isSearchActive(appliedSearch.value));

function applySearch() {
    const seconds = hoursToSeconds(searchForm.hours);
    appliedSearch.value = {
        role: searchForm.role.trim(),
        hoursPerWeek: seconds !== null ? seconds / 3600 : null,
    };
    if (searchForm.from !== null || searchForm.to !== null) {
        range.value = normalizeRange(searchForm.from ?? range.value.from, searchForm.to);
        searchForm.from = range.value.from;
        searchForm.to = range.value.to;
    }
}

function clearSearch() {
    searchForm.role = '';
    searchForm.hours = '';
    searchForm.from = null;
    searchForm.to = null;
    appliedSearch.value = { role: '', hoursPerWeek: null };
}

// Paging keeps the search; it is checked against the new weeks
function page(direction: 1 | -1) {
    range.value = pageRange(range.value, direction);
    if (searchForm.from !== null || searchForm.to !== null) {
        searchForm.from = range.value.from;
        searchForm.to = range.value.to;
    }
}

function findSomeone(role: TeamUnassignedRole) {
    const weeks = Object.keys(role.weeks).sort();
    const maxSeconds = Math.max(0, ...Object.values(role.weeks));
    searchForm.role = role.role_label ?? '';
    searchForm.hours = maxSeconds > 0 ? String(Math.round((maxSeconds / 3600) * 4) / 4) : '';
    searchForm.from = weeks[0] ?? null;
    searchForm.to = weeks[weeks.length - 1] ?? null;
    applySearch();
}

const teamQuery = computed(() => buildTeamQuery(range.value, filters, appliedSearch.value));
const { people, weeks, unassignedRoles, isLoading, isFetching } = useResourcingTeamQuery(teamQuery);

// Utilization flag chips (U-D12): a separate light query for the current month, only with utilization:view:all
const utilizationMonth = getLocalizedDayJs().format('YYYY-MM');
const { data: utilizationReport } = useUtilizationMonthQuery(() =>
    canViewAllUtilization() ? { month: utilizationMonth, includePlaceholders: true } : null
);
const utilizationFlags = computed(() => flagsByMember(utilizationReport.value, utilizationMonth));
// The organization's amber band decides the "under target" flag (A8)
const { organization } = useOrganizationQuery(getCurrentOrganizationId()!);
const amberPoints = computed(() => organization.value?.utilization_amber_points ?? AMBER_POINTS);

const MINE_HINT =
    'Shows you and people booked on projects you belong to. Turn off to see the whole team.';
const PLACEHOLDERS_INFO =
    'Include placeholder people (unfilled roles you plan with) in the list and totals.';

const orderedPeople = computed(() => orderPeople(people.value, searchActive.value));
const matchCount = computed(() => people.value.filter((person) => person.matches).length);
// The weeks of the loaded data; before the first response, the weeks of the range
const visibleWeeks = computed(() =>
    weeks.value.length > 0
        ? weeks.value
        : Array.from({ length: weekCount(range.value.from, range.value.to) }, (_, i) =>
              addWeeks(range.value.from, i)
          )
);

const { members } = useMembersQuery({ enabled: () => canViewMembers() });
const departments = computed(() => departmentsOf([...members.value, ...people.value]));

const typeValue = computed({
    get: () => filters.type ?? ALL,
    set: (value: string) => {
        filters.type = value === ALL ? null : (value as MemberEmploymentType);
    },
});
const departmentValue = computed({
    get: () => filters.department ?? ALL,
    set: (value: string) => {
        filters.department = value === ALL ? null : value;
    },
});

const rangeLabel = computed(() => `${weekLabel(range.value.from)} – ${weekLabel(range.value.to)}`);

// "Book onto project…"
const booking = ref<{ person: TeamPerson; monday: string; freeHours: number } | null>(null);
const showBooking = ref(false);
function openBooking(person: TeamPerson, monday: string, freeHours: number) {
    booking.value = { person, monday, freeHours };
    showBooking.value = true;
}
</script>

<template>
    <AppLayout title="Resourcing" data-testid="resourcing_view">
        <MainContainer
            class="py-5 border-b border-default-background-separator flex justify-between items-center">
            <PageTitle :icon="CalendarRange" title="Resourcing"></PageTitle>
        </MainContainer>
        <MainContainer class="py-4 space-y-4">
            <form
                class="flex flex-wrap items-center gap-2 rounded-lg border border-card-border bg-card-background px-3 py-2.5"
                role="search"
                aria-label="Find someone"
                @submit.prevent="applySearch">
                <span class="text-sm font-semibold text-text-primary pr-1">Find someone</span>
                <TextInput
                    v-model="searchForm.role"
                    name="teamSearchRole"
                    aria-label="Role"
                    placeholder="Role, e.g. Designer"
                    class="w-44" />
                <TextInput
                    v-model="searchForm.hours"
                    name="teamSearchHours"
                    aria-label="Hours per week"
                    type="number"
                    min="0"
                    max="168"
                    step="0.5"
                    placeholder="h / week"
                    class="w-28" />
                <div class="w-40">
                    <ResourcingDateInput v-model="searchForm.from" placeholder="From" clearable />
                </div>
                <div class="w-40">
                    <ResourcingDateInput v-model="searchForm.to" placeholder="To" clearable />
                </div>
                <Button type="submit" size="default">
                    <Search class="size-4" />
                    Search
                </Button>
                <Button
                    v-if="searchActive"
                    type="button"
                    variant="ghost"
                    size="default"
                    @click="clearSearch">
                    <X class="size-4" />
                    Clear
                </Button>
                <span v-if="searchActive" class="text-sm text-text-secondary">
                    {{ matchCount }} {{ matchCount === 1 ? 'match' : 'matches' }}, most free first
                </span>
            </form>

            <div class="flex flex-wrap items-center gap-3 text-sm">
                <span class="flex items-center gap-1">
                    <label class="flex items-center gap-2 text-text-primary">
                        <input
                            v-model="filters.mine"
                            type="checkbox"
                            name="teamFilterMine"
                            :aria-description="MINE_HINT"
                            class="rounded border-input-border bg-transparent text-accent-500 focus:ring-ring" />
                        Only people on my projects
                    </label>
                    <InfoTip label="Only people on my projects" :text="MINE_HINT" />
                </span>
                <span class="flex items-center gap-1">
                    <label class="flex items-center gap-2 text-text-primary">
                        <input
                            v-model="filters.placeholders"
                            type="checkbox"
                            name="teamFilterPlaceholders"
                            class="rounded border-input-border bg-transparent text-accent-500 focus:ring-ring" />
                        Placeholders
                    </label>
                    <InfoTip label="Placeholders" :text="PLACEHOLDERS_INFO" />
                </span>
                <Select v-model="typeValue">
                    <SelectTrigger size="sm" class="w-36" aria-label="Type">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem :value="ALL">All types</SelectItem>
                        <SelectItem
                            v-for="option in employmentTypeOptions"
                            :key="option.value"
                            :value="option.value">
                            {{ option.label }}
                        </SelectItem>
                    </SelectContent>
                </Select>
                <Select v-model="departmentValue">
                    <SelectTrigger size="sm" class="w-44" aria-label="Department">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem :value="ALL">All departments</SelectItem>
                        <SelectItem
                            v-for="department in departments"
                            :key="department"
                            :value="department">
                            {{ department }}
                        </SelectItem>
                    </SelectContent>
                </Select>
                <LoadingSpinner v-if="isFetching" class="size-4" />
                <span class="flex-1"></span>
                <div class="flex items-center gap-1 text-text-secondary">
                    <Button
                        variant="ghost"
                        size="icon"
                        aria-label="Previous weeks"
                        @click="page(-1)">
                        <ChevronLeft class="size-4" />
                    </Button>
                    <span class="tabular-nums">{{ rangeLabel }}</span>
                    <Button variant="ghost" size="icon" aria-label="Next weeks" @click="page(1)">
                        <ChevronRight class="size-4" />
                    </Button>
                </div>
            </div>

            <TeamTable
                :people="orderedPeople"
                :weeks="visibleWeeks"
                :search-active="searchActive"
                :can-plan="canPlanResourcing()"
                :loading="isLoading"
                :utilization-flags="utilizationFlags"
                :amber-points="amberPoints"
                @book="openBooking" />

            <div class="text-xs text-text-tertiary flex flex-wrap gap-x-3 gap-y-1">
                <span>Firm load in % of capacity:</span>
                <span
                    ><span
                        class="inline-block size-2.5 rounded-sm bg-green-500/10 border border-card-border"></span>
                    under 80%</span
                >
                <span
                    ><span class="inline-block size-2.5 rounded-sm bg-green-500/30"></span>
                    80–100%</span
                >
                <span
                    ><span class="inline-block size-2.5 rounded-sm bg-red-500/30"></span> over
                    100%</span
                >
                <span>hatched: leave or holiday</span>
                <Hint text="Tentative bookings, not counted in the load %." focusable>
                    <span class="text-purple-600 dark:text-purple-300"
                        >+x% tent.: tentative, not counted in the main number</span
                    >
                </Hint>
            </div>

            <TeamUnassignedRoles :roles="unassignedRoles" @find-someone="findSomeone" />
        </MainContainer>

        <TeamBookModal
            v-if="booking"
            v-model:show="showBooking"
            :member-id="booking.person.member_id"
            :member-name="booking.person.name"
            :monday="booking.monday"
            :free-hours="booking.freeHours" />
    </AppLayout>
</template>
