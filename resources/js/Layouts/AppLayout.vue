<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import ApplicationMark from '@/Components/ApplicationMark.vue';
import Banner from '@/Components/Banner.vue';
import OrganizationSwitcher from '@/Components/OrganizationSwitcher.vue';
import CurrentSidebarTimer from '@/Components/CurrentSidebarTimer.vue';
import {
    CalendarIcon,
    ChartBarIcon,
    ClockIcon,
    Cog6ToothIcon,
    CreditCardIcon,
    FolderIcon,
    HomeIcon,
    MagnifyingGlassIcon,
    TagIcon,
    UserCircleIcon,
    UserGroupIcon,
    XMarkIcon,
    DocumentTextIcon,
    TableCellsIcon,
    UserIcon,
    QuestionMarkCircleIcon,
} from '@heroicons/vue/20/solid';
import { CalendarRange, PanelLeft } from '@lucide/vue';
import NavigationSidebarItem from '@/Components/NavigationSidebarItem.vue';
import UserSettingsIcon from '@/Components/UserSettingsIcon.vue';
import MainContainer from '@/packages/ui/src/MainContainer.vue';
import { computed, nextTick, onMounted, onUnmounted, provide, ref } from 'vue';
import NotificationContainer from '@/Components/NotificationContainer.vue';
import { initializeStores } from '@/utils/init';
import { useCurrentTimeEntryStore } from '@/utils/useCurrentTimeEntry';
import {
    canManageBilling,
    canUpdateOrganization,
    canViewAllResourcing,
    canViewAllUtilization,
    canViewClients,
    canViewInvoices,
    canViewMembers,
    canViewOwnUtilization,
    canViewPlanVsActual,
    canViewProjects,
    canViewReport,
    canViewTags,
} from '@/utils/permissions';
import { canUseBillableRates, isBillingActivated, isInvoicingActivated } from '@/utils/billing';
import UpgradeModal from '@/packages/ui/src/UpgradeModal.vue';
import { billableRatesLockKey } from '@/packages/ui/src/utils/useBillableRatesLock';
import { upgradeCtaKey } from '@/packages/ui/src/UpgradeModal/useUpgradeCta';
import type { User } from '@/types/models';
import { ArrowsRightLeftIcon } from '@heroicons/vue/16/solid';
import { fetchToken, isTokenValid } from '@/utils/session';
import UpdateSidebarNotification from '@/Components/UpdateSidebarNotification.vue';
import BillingBanner from '@/Components/Billing/BillingBanner.vue';
import SidebarPlanStatus from '@/Components/Billing/SidebarPlanStatus.vue';
import UserTimezoneMismatchModal from '@/Components/Common/User/UserTimezoneMismatchModal.vue';
import { useTheme } from '@/utils/theme';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { getCurrentOrganizationId } from '@/utils/useUser';
import LoadingSpinner from '@/packages/ui/src/LoadingSpinner.vue';
import { twMerge } from 'tailwind-merge';
import IconButton from '@/packages/ui/src/Buttons/IconButton.vue';
import { commandPaletteShortcutLabel } from '@/utils/platformShortcut';
import { openFeedback } from '@/utils/feedback';
import { CommandPaletteProvider } from '@/Components/CommandPalette';
import { useCommandPalette } from '@/utils/useCommandPalette';
import { provideProjectShortcuts } from '@/utils/useProjectShortcuts';
import NotificationBell from '@/Components/NotificationBell.vue';
import { CheckBadgeIcon } from '@heroicons/vue/20/solid';
import { useTimesheetSummaryQuery } from '@/utils/timesheet/useTimesheetApproval';

const { openPalette } = useCommandPalette();

defineProps({
    title: String,
    mainClass: String,
});

const showSidebarMenu = ref(false);
const sidebarVisible = ref(false);
// A8: the mobile drawer behaves like a dialog: focus moves into it, Escape closes it, focus goes back
const sidebarElement = ref<HTMLElement | null>(null);

function openSidebar() {
    showSidebarMenu.value = true;
    nextTick(() => {
        requestAnimationFrame(() => {
            sidebarVisible.value = true;
            sidebarElement.value
                ?.querySelector<HTMLElement>('[data-sidebar-close]')
                ?.focus({ preventScroll: true });
        });
    });
}

function closeSidebar() {
    if (!showSidebarMenu.value) {
        return;
    }
    sidebarVisible.value = false;
    setTimeout(() => {
        showSidebarMenu.value = false;
        document.querySelector<HTMLElement>('[data-sidebar-open]')?.focus({ preventScroll: true });
    }, 200);
}

function onSidebarKeydown(event: KeyboardEvent) {
    if (event.key === 'Escape' && showSidebarMenu.value) {
        event.stopPropagation();
        closeSidebar();
    }
}

const commandPaletteShortcut = commandPaletteShortcutLabel();

const isUnloading = ref(false);

const { organization, isLoading: isOrganizationLoading } = useOrganizationQuery(
    getCurrentOrganizationId()!
);

provide('organization', organization);
// Scheduled, pinned and recently tracked projects at the top of every project picker
provideProjectShortcuts();

// Fork: the Approvals link shows for approvers and for whoever can approve everybody
const { data: timesheetSummary } = useTimesheetSummaryQuery();
const showApprovals = computed(
    () => !!timesheetSummary.value?.is_approver || !!timesheetSummary.value?.can_approve_all
);

const showBillableRatesUpgradeModal = ref(false);
provide(billableRatesLockKey, {
    locked: computed(() => !canUseBillableRates()),
    requestUpgrade: () => {
        showBillableRatesUpgradeModal.value = true;
    },
});

provide(upgradeCtaKey, {
    canUpgrade: computed(() => isBillingActivated() && canManageBilling()),
    goToBilling: () => router.visit('/billing'),
});

onMounted(async () => {
    useTheme();
    // make sure that the initial requests are only loaded once, this can be removed once we move away from inertia
    if (window.initialDataLoaded !== true) {
        window.initialDataLoaded = true;
        initializeStores();
    }
    window.onbeforeunload = () => {
        isUnloading.value = true;
    };
    window.onfocus = async () => {
        if (!isTokenValid()) {
            await fetchToken();
        }
        setTimeout(() => {
            // TanStack Query automatically refetches on window focus
            // Only refresh non-migrated stores
            if (isUnloading.value === false) {
                useCurrentTimeEntryStore().fetchCurrentTimeEntry();
            }
        }, 100);
    };
    // A8: a timer started or stopped in another tab or device shows up here without a reload.
    // Focus alone misses tab switches, so also sync when the tab becomes visible and once a minute.
    document.addEventListener('visibilitychange', syncRunningTimer);
    timerSyncInterval = setInterval(syncRunningTimer, TIMER_SYNC_INTERVAL_MS);
});

const TIMER_SYNC_INTERVAL_MS = 60_000;
let timerSyncInterval: ReturnType<typeof setInterval> | null = null;

function syncRunningTimer() {
    if (document.visibilityState !== 'visible' || isUnloading.value) {
        return;
    }
    if (!page.props.auth.user.current_team_id) {
        return;
    }
    useCurrentTimeEntryStore()
        .fetchCurrentTimeEntry({ onlyIfChanged: true })
        .catch(() => {
            // Background sync: the next tick or focus tries again
        });
}

onUnmounted(() => {
    document.removeEventListener('visibilitychange', syncRunningTimer);
    if (timerSyncInterval !== null) {
        clearInterval(timerSyncInterval);
        timerSyncInterval = null;
    }
});
// A8: sidebar links without a named route (Billing) are current by path
function isCurrentPath(path: string) {
    return typeof window !== 'undefined' && window.location.pathname.startsWith(path);
}

const page = usePage<{
    has_services_extension?: boolean;
    auth: {
        user: User;
    };
}>();
</script>

<template>
    <div v-bind="$attrs" class="flex flex-wrap bg-background text-text-secondary">
        <!-- Mobile sidebar overlay -->
        <Teleport to="body">
            <div v-if="showSidebarMenu" class="fixed inset-0 z-40 lg:hidden" @click="closeSidebar">
                <div
                    class="absolute inset-0 bg-default-background transition-opacity duration-200"
                    :class="sidebarVisible ? 'opacity-50' : 'opacity-0'" />
            </div>
        </Teleport>

        <div
            ref="sidebarElement"
            :class="[
                sidebarVisible
                    ? 'max-lg:translate-x-0 max-lg:shadow-xl'
                    : 'max-lg:-translate-x-full',
            ]"
            class="flex-shrink-0 h-screen fixed w-[280px] px-2.5 py-4 hidden lg:flex flex-col justify-between bg-background border-r border-default-background-separator max-lg:z-50 max-lg:transition-transform max-lg:duration-200 max-lg:ease-in-out lg:w-[230px] lg:border-r-0"
            :style="showSidebarMenu ? { display: 'flex' } : undefined"
            :role="showSidebarMenu ? 'dialog' : undefined"
            :aria-modal="showSidebarMenu ? 'true' : undefined"
            :aria-label="showSidebarMenu ? 'Menu' : undefined"
            @keydown="onSidebarKeydown">
            <div class="flex flex-col h-full">
                <a
                    href="/time"
                    aria-label="A8 Time - Solidtime home"
                    class="flex items-center gap-2 px-2 pb-4 text-text-primary">
                    <ApplicationMark class="h-10 w-10" />
                    <span class="flex flex-col"
                        ><span class="text-sm font-semibold">A8 Time</span
                        ><span class="text-xs text-text-secondary">Solidtime</span></span
                    >
                </a>
                <div
                    class="border-b border-default-background-separator pb-2 flex items-center gap-1">
                    <div class="flex-1 min-w-0 overflow-hidden">
                        <OrganizationSwitcher></OrganizationSwitcher>
                    </div>
                    <NotificationBell />
                    <IconButton
                        label="Close menu"
                        class="h-7 w-7 flex-shrink-0 lg:hidden"
                        data-sidebar-close
                        @click="closeSidebar">
                        <XMarkIcon class="h-4 w-4 text-icon-default" />
                    </IconButton>
                </div>
                <!-- A8: a visible search field instead of an unlabeled magnifier -->
                <button
                    type="button"
                    class="mt-2 mb-2 flex w-full items-center gap-2 rounded-md border border-border-secondary bg-card-background/50 px-2 py-1.5 text-sm text-text-tertiary transition hover:text-text-secondary hover:border-border-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    data-testid="command_palette_button"
                    aria-label="Search and commands"
                    aria-keyshortcuts="Control+K Meta+K"
                    @click="openPalette">
                    <MagnifyingGlassIcon class="h-4 w-4 shrink-0 text-icon-default" />
                    <span class="flex-1 text-left">Search…</span>
                    <kbd
                        class="rounded border border-border-secondary px-1 font-sans text-[11px] leading-4 text-text-tertiary"
                        >{{ commandPaletteShortcut }}</kbd
                    >
                </button>
                <div class="border-b border-default-background-separator">
                    <CurrentSidebarTimer></CurrentSidebarTimer>
                </div>
                <div
                    class="overflow-y-scroll flex-1 w-full"
                    style="
                        scrollbar-width: thin;
                        scrollbar-color: var(--color-bg-primary) transparent;
                    ">
                    <nav class="pt-2">
                        <ul>
                            <NavigationSidebarItem
                                title="Dashboard"
                                :icon="HomeIcon"
                                :href="route('dashboard')"
                                :current="route().current('dashboard')"></NavigationSidebarItem>
                            <NavigationSidebarItem
                                title="Time"
                                :icon="ClockIcon"
                                :current="route().current('time')"
                                :href="route('time')"></NavigationSidebarItem>
                            <NavigationSidebarItem
                                title="Calendar"
                                :icon="CalendarIcon"
                                :current="route().current('calendar')"
                                :href="route('calendar')"></NavigationSidebarItem>
                            <NavigationSidebarItem
                                title="Timesheet"
                                :icon="TableCellsIcon"
                                :current="route().current('timesheet')"
                                :href="route('timesheet')"></NavigationSidebarItem>
                            <NavigationSidebarItem
                                v-if="showApprovals"
                                title="Approvals"
                                :icon="CheckBadgeIcon"
                                :badge="timesheetSummary?.pending_review_count"
                                :current="route().current('approvals')"
                                :href="route('approvals')"></NavigationSidebarItem>
                            <NavigationSidebarItem
                                title="Reporting"
                                :icon="ChartBarIcon"
                                :sub-items="[
                                    {
                                        title: 'Overview',
                                        route: 'reporting',
                                        show: true,
                                    },
                                    {
                                        title: 'Detailed',
                                        route: 'reporting.detailed',
                                        show: true,
                                    },
                                    {
                                        title: 'Shared',
                                        route: 'reporting.shared',
                                        show: canViewReport(),
                                    },
                                    {
                                        title: 'Utilization',
                                        route: 'reporting.utilization',
                                        show: canViewAllUtilization() || canViewOwnUtilization(),
                                    },
                                    {
                                        title: 'Departments',
                                        route: 'reporting.departments',
                                        show: canViewAllUtilization() || canViewOwnUtilization(),
                                    },
                                    {
                                        title: 'Plan vs actual',
                                        route: 'reporting.plan-vs-actual',
                                        show: canViewPlanVsActual(),
                                    },
                                ]"
                                :current="
                                    route().current('reporting') ||
                                    route().current('reporting.detailed') ||
                                    route().current('reporting.shared') ||
                                    route().current('reporting.utilization') ||
                                    route().current('reporting.departments') ||
                                    route().current('reporting.plan-vs-actual')
                                "
                                :href="route('reporting')">
                            </NavigationSidebarItem>
                            <NavigationSidebarItem
                                v-if="canViewAllResourcing()"
                                title="Resourcing"
                                :icon="CalendarRange"
                                :current="route().current('resourcing')"
                                :href="route('resourcing')"></NavigationSidebarItem>
                        </ul>
                    </nav>

                    <div class="text-text-tertiary text-xs font-semibold pt-5 pb-1.5">Manage</div>

                    <nav>
                        <ul>
                            <NavigationSidebarItem
                                v-if="canViewProjects()"
                                title="Projects"
                                :icon="FolderIcon"
                                :href="route('projects')"
                                :current="route().current('projects')"></NavigationSidebarItem>
                            <NavigationSidebarItem
                                v-if="canViewClients()"
                                title="Clients"
                                :icon="UserCircleIcon"
                                :current="route().current('clients')"
                                :href="route('clients')"></NavigationSidebarItem>
                            <NavigationSidebarItem
                                v-if="canViewMembers()"
                                title="Members"
                                :icon="UserGroupIcon"
                                :current="route().current('members')"
                                :href="route('members')"></NavigationSidebarItem>
                            <NavigationSidebarItem
                                v-if="canViewTags()"
                                title="Tags"
                                :icon="TagIcon"
                                :current="route().current('tags')"
                                :href="route('tags')"></NavigationSidebarItem>
                            <NavigationSidebarItem
                                v-if="isInvoicingActivated() && canViewInvoices()"
                                title="Invoices"
                                :icon="DocumentTextIcon"
                                :current="
                                    route().current('invoices') || route().current('invoices.*')
                                "
                                href="/invoices"></NavigationSidebarItem>
                        </ul>
                    </nav>
                    <div
                        v-if="canUpdateOrganization()"
                        class="text-text-tertiary text-xs font-semibold pt-5 pb-1.5">
                        Admin
                    </div>

                    <nav>
                        <ul>
                            <NavigationSidebarItem
                                v-if="canManageBilling() && isBillingActivated()"
                                title="Billing"
                                :icon="CreditCardIcon"
                                :current="isCurrentPath('/billing')"
                                href="/billing"></NavigationSidebarItem>
                            <NavigationSidebarItem
                                v-if="canUpdateOrganization()"
                                title="Import / Export"
                                :icon="ArrowsRightLeftIcon"
                                :current="route().current('import')"
                                :href="route('import')"></NavigationSidebarItem>
                            <NavigationSidebarItem
                                v-if="canUpdateOrganization()"
                                title="Organization settings"
                                :icon="Cog6ToothIcon"
                                :href="
                                    route(
                                        'organizations.show',
                                        page.props.auth.user.current_team.id
                                    )
                                "
                                :current="
                                    route().current(
                                        'organizations.show',
                                        page.props.auth.user.current_team.id
                                    )
                                "></NavigationSidebarItem>
                        </ul>
                    </nav>
                </div>
                <div class="justify-self-end">
                    <UpdateSidebarNotification
                        :breaks-enabled="organization?.breaks_enabled"></UpdateSidebarNotification>
                    <SidebarPlanStatus v-if="isBillingActivated() && canManageBilling()" />
                    <ul
                        class="border-t border-default-background-separator pt-3 gap-1 flex justify-between items-center">
                        <UserSettingsIcon></UserSettingsIcon>

                        <!-- A8: a person icon, so it isn't mistaken for the organization settings cog -->
                        <NavigationSidebarItem
                            class="flex-1"
                            title="Profile settings"
                            :icon="UserIcon"
                            :current="route().current('profile.show')"
                            :href="route('profile.show')"></NavigationSidebarItem>

                        <IconButton
                            v-if="page.props.has_services_extension"
                            label="Send feedback"
                            class="ml-2 h-6 w-6 rounded-full"
                            @click="openFeedback">
                            <QuestionMarkCircleIcon class="h-4 w-4 text-icon-default" />
                        </IconButton>
                    </ul>
                </div>
            </div>
        </div>
        <div class="flex-1 lg:ml-[230px] min-w-0">
            <div
                class="h-screen overflow-y-auto flex flex-col bg-default-background border-l border-default-background-separator">
                <div
                    class="lg:hidden w-full px-3 py-1 border-b border-b-default-background-separator text-text-secondary flex justify-between items-center">
                    <IconButton
                        data-sidebar-open
                        label="Open menu"
                        class="h-7 w-7 shrink-0"
                        :aria-expanded="showSidebarMenu"
                        @click="openSidebar">
                        <PanelLeft class="h-4 w-4 text-icon-default" />
                    </IconButton>
                    <div class="flex items-center gap-1">
                        <OrganizationSwitcher></OrganizationSwitcher>
                        <NotificationBell />
                        <IconButton
                            label="Search and commands"
                            :shortcut="commandPaletteShortcut"
                            class="h-7 w-7 shrink-0"
                            data-testid="command_palette_button_mobile"
                            @click="openPalette">
                            <MagnifyingGlassIcon class="h-4 w-4 text-icon-default" />
                        </IconButton>
                    </div>
                </div>

                <Head :title="title" />

                <!-- Page Heading -->
                <Banner />
                <BillingBanner v-if="isBillingActivated()" />

                <header
                    v-if="$slots.header"
                    class="bg-default-background border-b border-default-background-separator shadow">
                    <div class="pt-8 pb-3">
                        <MainContainer>
                            <slot name="header" />
                        </MainContainer>
                    </div>
                </header>

                <!-- Page Content -->
                <main :class="twMerge('pb-28 relative flex-1', mainClass)">
                    <div
                        v-if="isOrganizationLoading"
                        class="flex items-center justify-center h-screen">
                        <LoadingSpinner />
                    </div>
                    <slot v-else />
                </main>
            </div>
        </div>
    </div>
    <NotificationContainer></NotificationContainer>
    <UserTimezoneMismatchModal></UserTimezoneMismatchModal>
    <CommandPaletteProvider></CommandPaletteProvider>
    <UpgradeModal v-model:show="showBillableRatesUpgradeModal" feature="billable-rates" />
</template>
