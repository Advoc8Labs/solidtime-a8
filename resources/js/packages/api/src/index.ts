import type {
    ApiOf,
    ZodiosResponseByAlias,
    ZodiosBodyByAlias,
    ZodiosQueryParamsByAlias,
} from '@zodios/core';
import { createApiClient } from './openapi.json.client';

export type SolidTimeApi = ApiOf<typeof api>;

export type InvitationsIndexResponse = ZodiosResponseByAlias<SolidTimeApi, 'getInvitations'>;

export type CreateInvitationBody = ZodiosBodyByAlias<SolidTimeApi, 'invite'>;

export type Invitation = InvitationsIndexResponse['data'][0];

export type TimeEntryResponse = ZodiosResponseByAlias<SolidTimeApi, 'getTimeEntries'>;
export type TimeEntry = TimeEntryResponse['data'][0];
export type TimeEntryType = TimeEntry['type'];

export type CreateTimeEntryBody = ZodiosBodyByAlias<SolidTimeApi, 'createTimeEntry'>;

export type UpdateMultipleTimeEntriesBody = ZodiosBodyByAlias<
    SolidTimeApi,
    'updateMultipleTimeEntries'
>;

export type UpdateMultipleTimeEntriesChangeset = UpdateMultipleTimeEntriesBody['changes'];

export type ProjectResponse = ZodiosResponseByAlias<SolidTimeApi, 'getProjects'>;
export type Project = ProjectResponse['data'][0];

export type CreateProjectBody = ZodiosBodyByAlias<SolidTimeApi, 'createProject'>;

export type UpdateProjectBody = ZodiosBodyByAlias<SolidTimeApi, 'updateProject'>;

export type ProjectMemberResponse = ZodiosResponseByAlias<SolidTimeApi, 'getProjectMembers'>;

export type CreateProjectMemberBody = ZodiosBodyByAlias<SolidTimeApi, 'createProjectMember'>;

export type UpdateProjectMemberBody = ZodiosBodyByAlias<SolidTimeApi, 'updateProjectMember'>;

export type ProjectMember = ProjectMemberResponse['data'][0];

export type CreateTaskBody = ZodiosBodyByAlias<SolidTimeApi, 'createTask'>;

export type CreateClientBody = ZodiosBodyByAlias<SolidTimeApi, 'createClient'>;
export type UpdateClientBody = ZodiosBodyByAlias<SolidTimeApi, 'updateClient'>;

export type TagIndexResponse = ZodiosResponseByAlias<SolidTimeApi, 'getTags'>;
export type Tag = TagIndexResponse['data'][0];

export type TaskIndexResponse = ZodiosResponseByAlias<SolidTimeApi, 'getTasks'>;
export type Task = TaskIndexResponse['data'][0];

export type UpdateTaskBody = ZodiosBodyByAlias<SolidTimeApi, 'updateTask'>;

export type ClientIndexResponse = ZodiosResponseByAlias<SolidTimeApi, 'getClients'>;
export type Client = ClientIndexResponse['data'][0];

export type MemberIndexResponse = ZodiosResponseByAlias<SolidTimeApi, 'getMembers'>;
export type Member = MemberIndexResponse['data'][0];

export type UpdateMemberBody = ZodiosBodyByAlias<SolidTimeApi, 'updateMember'>;
export type MemberEmploymentType = Member['employment_type'];
export type MemberContractCapPeriod = NonNullable<Member['contract_cap_period']>;

export type MemberLeave = ZodiosResponseByAlias<SolidTimeApi, 'getMemberLeaves'>['data'][0];
export type MemberLeaveKind = MemberLeave['kind'];
export type CreateMemberLeaveBody = ZodiosBodyByAlias<SolidTimeApi, 'createMemberLeave'>;
export type UpdateMemberLeaveBody = ZodiosBodyByAlias<SolidTimeApi, 'updateMemberLeave'>;

export type Holiday = ZodiosResponseByAlias<SolidTimeApi, 'getHolidays'>['data'][0];
export type CreateHolidayBody = ZodiosBodyByAlias<SolidTimeApi, 'createHoliday'>;

export type UtilizationTargetDefault = ZodiosResponseByAlias<
    SolidTimeApi,
    'getUtilizationTargetDefaults'
>['data'][0];
export type UtilizationTargetKind = UtilizationTargetDefault['kind'];
export type CreateUtilizationTargetDefaultBody = ZodiosBodyByAlias<
    SolidTimeApi,
    'createUtilizationTargetDefault'
>;
export type UpdateUtilizationTargetDefaultBody = ZodiosBodyByAlias<
    SolidTimeApi,
    'updateUtilizationTargetDefault'
>;

export type InviteMemberBody = ZodiosBodyByAlias<SolidTimeApi, 'invite'>;
export type MemberRole = InviteMemberBody['role'];

export type CreateTagBody = ZodiosBodyByAlias<SolidTimeApi, 'createTag'>;
export type UpdateTagBody = ZodiosBodyByAlias<SolidTimeApi, 'updateTag'>;

export type ImportType = ZodiosResponseByAlias<SolidTimeApi, 'getImporters'>['data'][0];
export type Import = ZodiosResponseByAlias<SolidTimeApi, 'getImport'>['data'];
export type ImportReport = NonNullable<Import['report']>;

export type ReportingResponse = ZodiosResponseByAlias<SolidTimeApi, 'getAggregatedTimeEntries'>;

export type AggregatedTimeEntries = ReportingResponse['data'];
export type GroupedDataEntries = ReportingResponse['data']['grouped_data'];

export type TimeEntriesQueryParams = ZodiosQueryParamsByAlias<SolidTimeApi, 'getTimeEntries'>;

export type AggregatedTimeEntriesQueryParams = ZodiosQueryParamsByAlias<
    SolidTimeApi,
    'getAggregatedTimeEntries'
> & {
    start: string;
    end: string;
    rounding_type?: string;
    rounding_minutes?: number;
};

export type OrganizationResponse = ZodiosResponseByAlias<SolidTimeApi, 'getOrganization'>;

export type Organization = ZodiosResponseByAlias<SolidTimeApi, 'getOrganization'>['data'];

export type UpdateOrganizationBody = ZodiosBodyByAlias<SolidTimeApi, 'updateOrganization'>;

export type MyMemberships = ZodiosResponseByAlias<SolidTimeApi, 'getMyMemberships'>['data'];

export type MyMembership = MyMemberships[0];

export type Export = ZodiosResponseByAlias<SolidTimeApi, 'getExport'>['data'];

export type ReportIndexResponse = ZodiosResponseByAlias<SolidTimeApi, 'getReports'>;

export type CreateReportBody = ZodiosBodyByAlias<SolidTimeApi, 'createReport'>;
export type UpdateReportBody = ZodiosBodyByAlias<SolidTimeApi, 'updateReport'>;
export type CreateReportBodyProperties = CreateReportBody['properties'];
export type Report = ReportIndexResponse['data'][0];

export type ProjectPlanResponse = ZodiosResponseByAlias<SolidTimeApi, 'getProjectPlan'>;
export type ProjectPlan = ProjectPlanResponse['data'];
export type PlanLine = ProjectPlan['lines'][0];
export type PlanLineWeek = PlanLine['weeks'][0];
export type PlanProject = ProjectPlan['project'];
export type PlanStatus = PlanProject['plan_status'];
export type PlanMember = ProjectPlan['members'][0];
export type PlanMemberWeek = PlanMember['weeks'][string];
export type PlanActual = ProjectPlan['actuals'][0];
export type PlanVersionSummary = NonNullable<ProjectPlan['latest_version']>;
export type UpdateProjectPlanBody = ZodiosBodyByAlias<SolidTimeApi, 'updateProjectPlan'>;
export type UpsertPlanCellsBody = ZodiosBodyByAlias<SolidTimeApi, 'upsertPlanCells'>;
export type PlanCell = UpsertPlanCellsBody['cells'][0];
export type ShiftProjectPlanBody = ZodiosBodyByAlias<SolidTimeApi, 'shiftProjectPlan'>;
export type PlanImportPreviewBody = ZodiosBodyByAlias<SolidTimeApi, 'previewPlanImport'>;
export type PlanImportPreview = ZodiosResponseByAlias<SolidTimeApi, 'previewPlanImport'>['data'];
export type PlanImportPreviewRow = PlanImportPreview['rows'][0];
export type PlanImportMatch = PlanImportPreviewRow['match'];
export type PlanImportCandidate = PlanImportMatch['candidates'][0];
export type PlanImportError = PlanImportPreview['errors'][0];
export type PlanImportCheck = PlanImportPreview['checks'][0];
export type PlanImportDateFormat = NonNullable<PlanImportPreviewBody['date_format']>;
export type CommitPlanImportBody = ZodiosBodyByAlias<SolidTimeApi, 'commitPlanImport'>;
export type PlanImportCommitRow = CommitPlanImportBody['rows'][0];
export type PlanImportMode = NonNullable<CommitPlanImportBody['mode']>;
export type CommitPlanImportResponse = ZodiosResponseByAlias<SolidTimeApi, 'commitPlanImport'>;
export type CopyProjectPlanBody = ZodiosBodyByAlias<SolidTimeApi, 'copyProjectPlan'>;
export type CopyProjectPlanResponse = ZodiosResponseByAlias<SolidTimeApi, 'copyProjectPlan'>;
export type CreateAllocationBody = ZodiosBodyByAlias<SolidTimeApi, 'createAllocation'>;
export type UpdateAllocationBody = ZodiosBodyByAlias<SolidTimeApi, 'updateAllocation'>;
export type ShiftAllocationBody = ZodiosBodyByAlias<SolidTimeApi, 'shiftAllocation'>;
export type StretchAllocationBody = ZodiosBodyByAlias<SolidTimeApi, 'stretchAllocation'>;
export type SplitAllocationBody = ZodiosBodyByAlias<SolidTimeApi, 'splitAllocation'>;
export type PlanVersionListResponse = ZodiosResponseByAlias<SolidTimeApi, 'getPlanVersions'>;
export type PlanVersion = PlanVersionListResponse['data'][0];
export type PlanVersionKind = PlanVersion['kind'];
export type ClientSignoff = PlanVersion['client_signoff'];
export type PlanVersionDetail = ZodiosResponseByAlias<SolidTimeApi, 'getPlanVersion'>['data'];
export type PlanVersionLine = PlanVersionDetail['lines'][0];
export type PlanDiff = PlanVersionDetail['diff'];
export type PlanDiffLine = PlanDiff['lines'][0];
export type PlanDiffLineChange = PlanDiffLine['change'];
export type CreatePlanVersionBody = ZodiosBodyByAlias<SolidTimeApi, 'createPlanVersion'>;
export type UpdatePlanVersionBody = ZodiosBodyByAlias<SolidTimeApi, 'updatePlanVersion'>;
export type RevertProjectPlanResponse = ZodiosResponseByAlias<SolidTimeApi, 'revertProjectPlan'>;
export type ProjectPlanTrackingResponse = ZodiosResponseByAlias<
    SolidTimeApi,
    'getProjectPlanTracking'
>;
export type ProjectPlanTracking = ProjectPlanTrackingResponse['data'];
export type PlanTrackingCompare = ProjectPlanTracking['compare'];
export type PlanTrackingStatus = ProjectPlanTracking['status'];
export type PlanTrackingKpis = ProjectPlanTracking['kpis'];
export type PlanTrackingAttentionItem = ProjectPlanTracking['attention'][0];
export type PlanTrackingAttentionType = PlanTrackingAttentionItem['type'];
export type PlanTrackingFix = PlanTrackingAttentionItem['fix'];
export type PlanTrackingFixAction = PlanTrackingFix['action'];
export type PlanTrackingWeek = ProjectPlanTracking['weeks'][0];
export type PlanTrackingPerson = ProjectPlanTracking['people'][0];
export type PlanTrackingPersonStatus = PlanTrackingPerson['status'];
export type PlanTrackingMoney = NonNullable<ProjectPlanTracking['money']>;
export type ResourcingTeamResponse = ZodiosResponseByAlias<SolidTimeApi, 'getResourcingTeam'>;
export type ResourcingTeamQuery = ZodiosQueryParamsByAlias<SolidTimeApi, 'getResourcingTeam'>;
export type TeamPerson = ResourcingTeamResponse['data'][0];
export type TeamWeek = TeamPerson['weeks'][string];
export type TeamProject = TeamWeek['projects'][0];
export type TeamUnassignedRole = ResourcingTeamResponse['unassigned_roles'][0];
export type ProjectShortcutsResponse = ZodiosResponseByAlias<SolidTimeApi, 'getProjectShortcuts'>;
export type ProjectShortcuts = ProjectShortcutsResponse['data'];
export type UtilizationReportResponse = ZodiosResponseByAlias<SolidTimeApi, 'getUtilizationReport'>;
export type UtilizationReportQuery = ZodiosQueryParamsByAlias<SolidTimeApi, 'getUtilizationReport'>;
export type UtilizationReport = UtilizationReportResponse['data'];
export type UtilizationPerson = UtilizationReport['people'][0];
export type UtilizationMonth = UtilizationReport['totals'][string];
export type MemberUtilizationResponse = ZodiosResponseByAlias<SolidTimeApi, 'getMemberUtilization'>;
export type MemberUtilization = MemberUtilizationResponse['data'];
export type UtilizationProject = MemberUtilization['projects'][0];
// A8: department utilization for a month or quarter, and its drill-down by project
export type UtilizationSummaryResponse = ZodiosResponseByAlias<
    SolidTimeApi,
    'getUtilizationSummary'
>;
export type UtilizationSummaryQuery = ZodiosQueryParamsByAlias<
    SolidTimeApi,
    'getUtilizationSummary'
>;
export type UtilizationSummary = UtilizationSummaryResponse['data'];
export type UtilizationSummaryRow = UtilizationSummary['people'][0];
export type UtilizationSummaryFigures = UtilizationSummary['totals'];
export type UtilizationBand = UtilizationSummaryRow['band'];
export type UtilizationSummaryMemberResponse = ZodiosResponseByAlias<
    SolidTimeApi,
    'getUtilizationSummaryMember'
>;
export type UtilizationSummaryProject = UtilizationSummaryMemberResponse['data']['projects'][0];
// A8: plan vs actual report
export type PlanVsActualResponse = ZodiosResponseByAlias<SolidTimeApi, 'getPlanVsActualReport'>;
export type PlanVsActualQuery = ZodiosQueryParamsByAlias<SolidTimeApi, 'getPlanVsActualReport'>;
export type PlanVsActualReport = PlanVsActualResponse['data'];
export type PlanVsActualProject = PlanVsActualReport['projects'][0];
export type PlanVsActualClient = PlanVsActualReport['clients'][0];
export type PlanVsActualFigures = PlanVsActualReport['totals'];
export type PlanVsActualStatus = PlanVsActualFigures['status'];
export type PlanVsActualMoney = NonNullable<PlanVsActualFigures['money']>;
export type PlanTrackingVariance = ProjectPlanTracking['variance'];
// A8: bulk member settings
export type UpdateMultipleMembersBody = ZodiosBodyByAlias<SolidTimeApi, 'updateMultipleMembers'>;
export type MyResourcingResponse = ZodiosResponseByAlias<SolidTimeApi, 'getMyResourcing'>;
export type MyResourcing = MyResourcingResponse['data'];
export type MyResourcingLine = MyResourcing['lines'][0];
export type MyResourcingWeek = MyResourcing['coming_up'][0];

export type Weekday = User['week_start'];

export type ApiTokenIndexResponse = ZodiosResponseByAlias<SolidTimeApi, 'getApiTokens'>;

export type CreateApiTokenBody = ZodiosBodyByAlias<SolidTimeApi, 'createApiToken'>;
export type ApiToken = ApiTokenIndexResponse['data'][0];

export type DetailedInvoiceResponse = ZodiosResponseByAlias<SolidTimeApi, 'getInvoice'>;

export type DetailedInvoice = DetailedInvoiceResponse['data'];

export type InvoiceIndexEntry = ZodiosResponseByAlias<SolidTimeApi, 'getInvoices'>['data'][0];
export type InvoiceRecipient = ZodiosResponseByAlias<
    SolidTimeApi,
    'getInvoiceRecipients'
>['data'][0];
export type InvoiceRecipientBody = ZodiosBodyByAlias<SolidTimeApi, 'createInvoiceRecipient'>;

export type UpdateInvoiceSettings = ZodiosBodyByAlias<SolidTimeApi, 'updateInvoiceSettings'>;

export type CreateInvoiceBody = ZodiosBodyByAlias<SolidTimeApi, 'createInvoice'>;

export type UpdateInvoiceBody = ZodiosBodyByAlias<SolidTimeApi, 'updateInvoice'>;

export type User = ZodiosResponseByAlias<SolidTimeApi, 'getMe'>['data'];
export type UpdateUserBody = ZodiosBodyByAlias<SolidTimeApi, 'updateUser'>;
export type DeleteUserBody = ZodiosBodyByAlias<SolidTimeApi, 'deleteUser'>;
export type DeleteOrganizationBody = ZodiosBodyByAlias<SolidTimeApi, 'deleteOrganization'>;

// Fork: timesheet approvals and the notification bell
export type MyTimesheet = ZodiosResponseByAlias<SolidTimeApi, 'getMyTimesheetDays'>['data'];
export type TimesheetDay = MyTimesheet['days'][0];
export type TimesheetDayStatus = TimesheetDay['status'];
export type TimesheetSummary = ZodiosResponseByAlias<SolidTimeApi, 'getMyTimesheetSummary'>['data'];
export type TimesheetReviewEntry = ZodiosResponseByAlias<
    SolidTimeApi,
    'getTimesheetApprovalEntries'
>['data'][0];
export type TimesheetApprovalsQuery = ZodiosQueryParamsByAlias<
    SolidTimeApi,
    'getTimesheetApprovals'
>;
export type NotificationList = ZodiosResponseByAlias<SolidTimeApi, 'getMyNotifications'>['data'];
export type AppNotification = NotificationList['notifications'][0];

const api: ReturnType<typeof createApiClient> = createApiClient('/api', { validate: 'none' });

export { createApiClient, api };
