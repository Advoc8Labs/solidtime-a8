// A8: the setup steps an admin sees on the dashboard until they are done or dismissed.

export type SetupStepId = 'client' | 'project' | 'people' | 'rates';

export interface SetupStep {
    id: SetupStepId;
    title: string;
    description: string;
    done: boolean;
}

export interface SetupChecklistData {
    clientCount: number;
    projects: { billable_rate: number | null }[];
    members: {
        is_placeholder: boolean;
        billable_rate: number | null;
        timesheet_approver_member_id: string | null;
    }[];
    organizationBillableRate: number | null;
}

export function setupChecklistSteps(data: SetupChecklistData): SetupStep[] {
    const people = data.members.filter((member) => !member.is_placeholder);
    const hasRate =
        data.organizationBillableRate !== null ||
        data.projects.some((project) => project.billable_rate !== null) ||
        data.members.some((member) => member.billable_rate !== null);
    const hasApprover = data.members.some((member) => member.timesheet_approver_member_id !== null);

    return [
        {
            id: 'client',
            title: 'Add a client',
            description: 'Group projects by the company you bill.',
            done: data.clientCount > 0,
        },
        {
            id: 'project',
            title: 'Create a project',
            description: 'Time is tracked against projects.',
            done: data.projects.length > 0,
        },
        {
            id: 'people',
            title: 'Invite people',
            description: 'Send invites from the Members page.',
            done: people.length > 1,
        },
        {
            id: 'rates',
            title: 'Set rates and approvers',
            description: 'Set a billable rate and who approves each timesheet.',
            done: hasRate && hasApprover,
        },
    ];
}

export function setupChecklistDismissedKey(organizationId: string): string {
    return `a8-setup-checklist-dismissed-${organizationId}`;
}
