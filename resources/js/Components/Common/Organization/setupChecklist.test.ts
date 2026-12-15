import { describe, expect, it } from 'vitest';
import { setupChecklistDismissedKey, setupChecklistSteps } from './setupChecklist';

const member = (overrides = {}) => ({
    is_placeholder: false,
    billable_rate: null,
    timesheet_approver_member_id: null,
    ...overrides,
});

describe('setupChecklistSteps', () => {
    it('marks every step open for a new organization', () => {
        const steps = setupChecklistSteps({
            clientCount: 0,
            projects: [],
            members: [member()],
            organizationBillableRate: null,
        });
        expect(steps.map((step) => step.id)).toEqual(['client', 'project', 'people', 'rates']);
        expect(steps.every((step) => !step.done)).toBe(true);
    });

    it('marks the steps done from existing data', () => {
        const steps = setupChecklistSteps({
            clientCount: 1,
            projects: [{ billable_rate: null }],
            members: [member(), member({ timesheet_approver_member_id: 'm1' })],
            organizationBillableRate: 10000,
        });
        expect(steps.every((step) => step.done)).toBe(true);
    });

    it('does not count placeholders as invited people', () => {
        const steps = setupChecklistSteps({
            clientCount: 0,
            projects: [],
            members: [member(), member({ is_placeholder: true })],
            organizationBillableRate: null,
        });
        expect(steps.find((step) => step.id === 'people')?.done).toBe(false);
    });

    it('needs both a rate and an approver for the rates step', () => {
        const rateOnly = setupChecklistSteps({
            clientCount: 0,
            projects: [{ billable_rate: 5000 }],
            members: [member()],
            organizationBillableRate: null,
        });
        expect(rateOnly.find((step) => step.id === 'rates')?.done).toBe(false);

        const both = setupChecklistSteps({
            clientCount: 0,
            projects: [],
            members: [member({ billable_rate: 5000, timesheet_approver_member_id: 'm2' })],
            organizationBillableRate: null,
        });
        expect(both.find((step) => step.id === 'rates')?.done).toBe(true);
    });
});

describe('setupChecklistDismissedKey', () => {
    it('is scoped to the organization', () => {
        expect(setupChecklistDismissedKey('org-1')).not.toBe(setupChecklistDismissedKey('org-2'));
    });
});
