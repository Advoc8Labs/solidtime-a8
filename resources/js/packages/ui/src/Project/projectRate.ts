/**
 * A8: what a project without its own rate bills at. BillableRateService picks the first rate that is set:
 * project member, project, member, organization.
 */
export function noProjectRateExplanation(
    formattedOrganizationRate: string | null | undefined
): string {
    const organizationRate = formattedOrganizationRate
        ? `the organization rate (${formattedOrganizationRate})`
        : 'the organization rate';
    return `No project rate. Each person is billed at their own member rate, or ${organizationRate} if they have none. Rates set under Project Members override both.`;
}
