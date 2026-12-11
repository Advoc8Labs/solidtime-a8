import { expect } from '@playwright/test';
import { PLAYWRIGHT_BASE_URL } from '../playwright/config';
import { test } from '../playwright/fixtures';
import { createProjectViaApi, createTimeEntryViaApi } from './utils/api';

test('test that the utilization report shows a person and opens the month in the side panel', async ({
    page,
    ctx,
}) => {
    const projectName = 'Utilization Project ' + Math.floor(1 + Math.random() * 10000);
    const project = await createProjectViaApi(ctx, { name: projectName, is_billable: true });

    // A personal target of 80%
    const memberResponse = await ctx.request.put(
        `${PLAYWRIGHT_BASE_URL}/api/v1/organizations/${ctx.orgId}/members/${ctx.memberId}`,
        { data: { utilization_target: 80 } }
    );
    expect(memberResponse.status()).toBe(200);

    // 2 billable hours today
    const entry = await createTimeEntryViaApi(ctx, {
        duration: '2h',
        projectId: project.id,
        billable: true,
    });

    await page.goto(PLAYWRIGHT_BASE_URL + '/reporting/utilization');
    await expect(page.getByTestId('utilization_view')).toBeVisible();

    // The month of the entry in the browser's timezone, which is also the user's timezone
    const entryMonth = await page.evaluate((start) => {
        const date = new Date(start);
        return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`;
    }, entry.start);

    const row = page.locator(`[data-testid="utilization_row"][data-member-id="${ctx.memberId}"]`);
    await expect(row).toBeVisible();
    await expect(row).toContainText('John Doe');
    await expect(row.getByTestId('utilization_target')).toHaveText('Target 80%');
    await expect(page.getByTestId('utilization_kpis')).toBeVisible();
    await expect(page.getByTestId('utilization_totals')).toBeVisible();
    await expect(page.getByTestId('utilization_no_targets')).toHaveCount(0);

    // Clicking the month opens the side panel with the project breakdown
    const cell = row.locator(`[data-testid="utilization_cell"][data-month="${entryMonth}"]`);
    await Promise.all([
        page.waitForResponse(
            (response) =>
                response.url().includes(`/utilization/members/${ctx.memberId}`) &&
                response.status() === 200
        ),
        cell.click(),
    ]);
    const panel = page.getByTestId('utilization_side_panel');
    await expect(panel).toBeVisible();
    await expect(panel).toContainText('John Doe');
    await expect(panel.getByTestId('utilization_figure_actual_billable')).toHaveText('2 h');
    const projectRow = panel.getByTestId('utilization_panel_project').filter({
        hasText: projectName,
    });
    await expect(projectRow).toBeVisible();
    // Tracked without a plan line: highlighted as off plan
    await expect(projectRow).toHaveAttribute('data-on-plan', 'false');

    await panel.getByRole('button', { name: 'Close' }).click();
    await expect(panel).toHaveCount(0);
});

test('test that an employee only sees their own row in the utilization report', async ({
    ctx,
    employee,
}) => {
    await employee.page.goto(PLAYWRIGHT_BASE_URL + '/reporting/utilization');
    await expect(employee.page.getByTestId('utilization_view')).toBeVisible();

    const rows = employee.page.getByTestId('utilization_row');
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toHaveAttribute('data-member-id', employee.memberId);
    await expect(rows.first()).not.toHaveAttribute('data-member-id', ctx.memberId);
    // The team filters are not offered
    await expect(employee.page.getByRole('combobox', { name: 'Department' })).toHaveCount(0);
});
