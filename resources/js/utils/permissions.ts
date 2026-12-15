import { usePage } from '@inertiajs/vue3';

const page = usePage<{
    auth: {
        permissions: string[];
    };
}>();

function currentUserHasPermission(permission: string) {
    if (Array.isArray(page.props.auth.permissions)) {
        return page.props.auth.permissions.includes(permission);
    }
    return false;
}

export function canUpdateOrganization() {
    return currentUserHasPermission('organizations:update');
}

// Pinned and recently tracked projects at the top of the project picker are personal, every member who tracks time has them
export function canUseProjectShortcuts() {
    return currentUserHasPermission('time-entries:create:own');
}

export function canViewProjects() {
    return currentUserHasPermission('projects:view');
}

export function canCreateProjects() {
    return currentUserHasPermission('projects:create');
}

export function canUpdateProjects() {
    return currentUserHasPermission('projects:update');
}

export function canDeleteProjects() {
    return currentUserHasPermission('projects:delete');
}

export function canViewProjectMembers() {
    return currentUserHasPermission('project-members:view');
}

export function canCreateTasks() {
    return currentUserHasPermission('tasks:create');
}

export function canUpdateTasks() {
    return currentUserHasPermission('tasks:update');
}

export function canDeleteTasks() {
    return currentUserHasPermission('tasks:delete');
}

export function canCreateClients() {
    return currentUserHasPermission('clients:create');
}

export function canUpdateClients() {
    return currentUserHasPermission('clients:update');
}

export function canDeleteClients() {
    return currentUserHasPermission('clients:delete');
}

export function canViewClients() {
    return currentUserHasPermission('clients:view');
}

export function canViewMembers() {
    return currentUserHasPermission('members:view');
}

export function canUpdateMembers() {
    return currentUserHasPermission('members:update');
}

export function canDeleteMembers() {
    return currentUserHasPermission('members:delete');
}

export function canMergeMembers() {
    return currentUserHasPermission('members:merge-into');
}

export function canMakeMembersPlaceholders() {
    return currentUserHasPermission('members:make-placeholder');
}

export function canInvitePlaceholderMembers() {
    return currentUserHasPermission('members:invite-placeholder');
}

export function canCreateInvitations() {
    return currentUserHasPermission('invitations:create');
}

export function canViewTags() {
    return currentUserHasPermission('tags:view');
}

export function canCreateTags() {
    return currentUserHasPermission('tags:create');
}

export function canUpdateTags() {
    return currentUserHasPermission('tags:update');
}

export function canDeleteTags() {
    return currentUserHasPermission('tags:delete');
}

export function canManageBilling() {
    return currentUserHasPermission('billing');
}

export function canViewReport() {
    return currentUserHasPermission('reports:view');
}
export function canUpdateReport() {
    return currentUserHasPermission('reports:update');
}
export function canDeleteReport() {
    return currentUserHasPermission('reports:delete');
}

export function canViewAllTimeEntries() {
    return currentUserHasPermission('time-entries:view:all');
}
export function canViewInvoices() {
    return currentUserHasPermission('invoices:view');
}
export function canUpdateInvoiceSettings() {
    return currentUserHasPermission('invoice-settings:update');
}
export function canCreateReports() {
    return currentUserHasPermission('reports:create');
}

// Resourcing: `:own` is the member's own plan lines (dashboard card, timer picker), `:all` every project's plan
// and the team view. Money (cost rate, bill and margin figures) needs `resourcing:view-costs`.
export function canViewOwnResourcing() {
    return currentUserHasPermission('resourcing:view:own');
}
export function canViewAllResourcing() {
    return currentUserHasPermission('resourcing:view:all');
}
export function canPlanResourcing() {
    return currentUserHasPermission('resourcing:plan');
}
export function canApproveResourcing() {
    return currentUserHasPermission('resourcing:approve');
}
export function canViewResourcingCosts() {
    return currentUserHasPermission('resourcing:view-costs');
}

// Fork: timesheet approvals. Members submit their own days; approvers are set per member,
// owners and admins can review everybody (but never their own days).
export function canSubmitTimesheet() {
    return currentUserHasPermission('timesheets:submit');
}

export function canApproveAllTimesheets() {
    return currentUserHasPermission('timesheets:approve:all');
}

export function canViewOwnUtilization() {
    return currentUserHasPermission('utilization:view:own');
}

export function canViewAllUtilization() {
    return currentUserHasPermission('utilization:view:all');
}
// A8 time suggestions panel (calendar and timesheet)
export function canUseTimeSuggestions() {
    return currentUserHasPermission('time-suggestions:use');
}

// A8: plan vs actual report (owner, admin, manager)
export function canViewPlanVsActual() {
    return currentUserHasPermission('plan-vs-actual:view');
}

// A8: only the owner can hand the organization to another member
export function canTransferOwnership() {
    return currentUserHasPermission('members:change-ownership');
}
