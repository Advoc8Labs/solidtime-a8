<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import {
    canViewAllUtilization,
    canViewOwnUtilization,
    canViewPlanVsActual,
    canViewReport,
} from '@/utils/permissions';
import { computed } from 'vue';
import { TabBar, TabBarItem } from '@/packages/ui/src';
import { reportingFilterQuery } from '@/Components/Common/Reporting/reportingUrlFilters';

const props = defineProps<{
    active: 'reporting' | 'detailed' | 'shared' | 'utilization' | 'departments' | 'plan-vs-actual';
}>();

const showSharedReports = computed(() => canViewReport());
const showUtilization = computed(() => canViewAllUtilization() || canViewOwnUtilization());

const tabs = computed(() => {
    const items = [
        { value: 'reporting', label: 'Overview', href: route('reporting') },
        { value: 'detailed', label: 'Detailed', href: route('reporting.detailed') },
    ];
    if (showSharedReports.value) {
        items.push({
            value: 'shared',
            // A8: the tab lists saved reports (public or not); the route stays reporting.shared
            label: 'Saved reports',
            href: route('reporting.shared'),
        });
    }
    if (showUtilization.value) {
        items.push({
            value: 'utilization',
            label: 'Utilization',
            href: route('reporting.utilization'),
        });
        items.push({
            value: 'departments',
            label: 'Departments',
            href: route('reporting.departments'),
        });
    }
    if (canViewPlanVsActual()) {
        items.push({
            value: 'plan-vs-actual',
            label: 'Plan vs actual',
            href: route('reporting.plan-vs-actual'),
        });
    }
    return items;
});

function hrefForTab(value: string) {
    return tabs.value.find((tab) => tab.value === value)?.href;
}

// A8: Overview and Detailed share their filters through the URL
const FILTER_TABS = ['reporting', 'detailed'];

function onTabChange(value: string | number) {
    const href = hrefForTab(String(value));
    if (href) {
        const carriesFilters =
            FILTER_TABS.includes(props.active) &&
            FILTER_TABS.includes(String(value)) &&
            typeof window !== 'undefined';
        router.visit(
            carriesFilters ? `${href}${reportingFilterQuery(window.location.search, true)}` : href
        );
    }
}

function onTabHover(value: string) {
    const href = hrefForTab(value);
    if (href) {
        router.prefetch(href, {}, { cacheFor: '1m' });
    }
}
</script>

<template>
    <TabBar :default-value="props.active" @update:model-value="onTabChange">
        <TabBarItem
            v-for="tab in tabs"
            :key="tab.value"
            :value="tab.value"
            @mouseenter="onTabHover(tab.value)">
            {{ tab.label }}
        </TabBarItem>
    </TabBar>
</template>
