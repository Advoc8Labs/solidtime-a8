import { describe, expect, it, vi } from 'vitest';
import { createNavigationCommands } from './commandPaletteCommands';

function commands(canViewApprovals: boolean) {
    const navigate = vi.fn();
    const list = createNavigationCommands(
        navigate,
        {
            canViewProjects: () => true,
            canViewClients: () => true,
            canViewMembers: () => true,
            canViewTags: () => true,
            canViewReport: () => true,
            canViewInvoices: () => true,
            canManageBilling: () => true,
            canUpdateOrganization: () => true,
            canViewApprovals: () => canViewApprovals,
        },
        { isInvoicingActivated: () => true, isBillingActivated: () => true },
        () => 'org-1'
    );
    return { list, navigate };
}

describe('createNavigationCommands', () => {
    it('opens the Timesheet page for "timesheet", not the Time page', () => {
        const { list, navigate } = commands(false);
        const timesheet = list.find((command) => command.id === 'nav-timesheet');
        expect(timesheet?.label).toBe('Go to Timesheet');
        timesheet?.action();
        expect(navigate).toHaveBeenCalledWith('timesheet');

        const withKeyword = list.filter((command) => command.keywords.includes('timesheet'));
        expect(withKeyword.map((command) => command.id)).not.toContain('nav-time');
    });

    it('offers Approvals only to people who see Approvals in the sidebar', () => {
        const approvals = (allowed: boolean) =>
            commands(allowed).list.find((command) => command.id === 'nav-approvals');
        expect(approvals(true)?.permission?.()).toBe(true);
        expect(approvals(false)?.permission?.()).toBe(false);
    });
});
