<script setup lang="ts">
import AppLayout from '@/Layouts/AppLayout.vue';
import TimeTracker from '@/Components/TimeTracker.vue';
import RecentlyTrackedTasksCard from '@/Components/Dashboard/RecentlyTrackedTasksCard.vue';
import LastSevenDaysCard from '@/Components/Dashboard/LastSevenDaysCard.vue';
import TeamActivityCard from '@/Components/Dashboard/TeamActivityCard.vue';
import ThisWeekOverview from '@/Components/Dashboard/ThisWeekOverview.vue';
import ActivityGraphCard from '@/Components/Dashboard/ActivityGraphCard.vue';
import MainContainer from '@/packages/ui/src/MainContainer.vue';
import { canViewAllUtilization, canViewMembers, canViewOwnUtilization } from '@/utils/permissions';
import { useQueryClient } from '@tanstack/vue-query';
import MyPlanCard from '@/Components/Dashboard/MyPlanCard.vue';
import { hasPlanContent } from '@/Components/Dashboard/myPlan';
import { useMyResourcingQuery } from '@/utils/useMyResourcing';
import { computed } from 'vue';
import UtilizationCard from '@/Components/Dashboard/UtilizationCard.vue';
import { useUtilizationMonthQuery } from '@/utils/useUtilization';
import { getCurrentMembershipId } from '@/utils/useUser';
import { getLocalizedDayJs } from '@/packages/ui/src/utils/time';
import OrganizationSetupChecklist from '@/Components/Common/Organization/OrganizationSetupChecklist.vue';

const queryClient = useQueryClient();

// Disabled without resourcing:view:own; the card is hidden without lines or upcoming hours
const { data: myPlan } = useMyResourcingQuery();
const showMyPlan = computed(() => hasPlanContent(myPlan.value));

// Utilization card (U-D12): the team for utilization:view:all, otherwise the own row for utilization:view:own
const today = getLocalizedDayJs().format('YYYY-MM-DD');
const utilizationMode = computed<'team' | 'own' | null>(() => {
    if (canViewAllUtilization()) {
        return 'team';
    }
    return canViewOwnUtilization() && getCurrentMembershipId() ? 'own' : null;
});
const { data: utilizationReport } = useUtilizationMonthQuery(() => {
    if (utilizationMode.value === null) {
        return null;
    }
    return {
        month: today.slice(0, 7),
        memberId: utilizationMode.value === 'own' ? getCurrentMembershipId() : undefined,
        includePlaceholders: true,
    };
});

const refreshDashboardData = () => {
    // Invalidate all dashboard queries to trigger refetching
    queryClient.invalidateQueries({ queryKey: ['latestTasks'] });
    queryClient.invalidateQueries({ queryKey: ['lastSevenDays'] });
    queryClient.invalidateQueries({ queryKey: ['dailyTrackedHours'] });
    queryClient.invalidateQueries({ queryKey: ['latestTeamActivity'] });
    queryClient.invalidateQueries({ queryKey: ['weeklyProjectOverview'] });
    queryClient.invalidateQueries({ queryKey: ['totalWeeklyTime'] });
    queryClient.invalidateQueries({ queryKey: ['totalWeeklyBillableTime'] });
    queryClient.invalidateQueries({ queryKey: ['totalWeeklyBillableAmount'] });
    queryClient.invalidateQueries({ queryKey: ['weeklyHistory'] });
    queryClient.invalidateQueries({ queryKey: ['timeEntries'] });
    queryClient.invalidateQueries({ queryKey: ['myResourcing'] });
    queryClient.invalidateQueries({ queryKey: ['utilization'] });
};
</script>

<template>
    <AppLayout title="Dashboard" data-testid="dashboard_view">
        <MainContainer
            class="pt-5 sm:pt-8 pb-4 sm:pb-6 border-b border-default-background-separator">
            <OrganizationSetupChecklist class="mb-4"></OrganizationSetupChecklist>
            <TimeTracker @change="refreshDashboardData"></TimeTracker>
        </MainContainer>

        <MainContainer
            v-if="showMyPlan && myPlan"
            class="pt-3 sm:pt-5 pb-4 sm:pb-6 border-b border-default-background-separator">
            <MyPlanCard :plan="myPlan"></MyPlanCard>
        </MainContainer>

        <MainContainer
            v-if="utilizationMode && utilizationReport"
            class="grid gap-2 sm:gap-4 grid-cols-1 md:grid-cols-2 xl:grid-cols-3 pt-3 sm:pt-5 pb-4 sm:pb-6 border-b border-default-background-separator items-stretch">
            <UtilizationCard
                :mode="utilizationMode"
                :report="utilizationReport"
                :today="today"></UtilizationCard>
        </MainContainer>

        <MainContainer
            class="grid gap-2 sm:gap-4 grid-cols-1 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 pt-3 sm:pt-5 pb-4 sm:pb-6 border-b border-default-background-separator items-stretch">
            <RecentlyTrackedTasksCard></RecentlyTrackedTasksCard>
            <LastSevenDaysCard></LastSevenDaysCard>
            <ActivityGraphCard></ActivityGraphCard>
            <TeamActivityCard v-if="canViewMembers()" class="flex lg:hidden xl:flex">
            </TeamActivityCard>
        </MainContainer>
        <MainContainer class="py-5">
            <ThisWeekOverview></ThisWeekOverview>
        </MainContainer>
    </AppLayout>
</template>
