import { expect } from '@playwright/test';
import type { Page } from '@playwright/test';
import { PLAYWRIGHT_BASE_URL } from '../playwright/config';
import { test } from '../playwright/fixtures';
import { createProjectViaApi, type TestContext } from './utils/api';

function isoDate(date: Date): string {
    return date.toISOString().slice(0, 10);
}

/** The monday of the current week and the sunday 4 weeks later: a 4-week plan window. */
function fourWeekWindow(): { startsOn: string; endsOn: string } {
    const today = new Date();
    const monday = new Date(
        Date.UTC(today.getUTCFullYear(), today.getUTCMonth(), today.getUTCDate())
    );
    monday.setUTCDate(monday.getUTCDate() - ((monday.getUTCDay() + 6) % 7));
    const end = new Date(monday);
    end.setUTCDate(end.getUTCDate() + 27);
    return { startsOn: isoDate(monday), endsOn: isoDate(end) };
}

async function createProjectWithWindow(ctx: TestContext, name: string) {
    const project = await createProjectViaApi(ctx, { name });
    const { startsOn, endsOn } = fourWeekWindow();
    const response = await ctx.request.put(
        `${PLAYWRIGHT_BASE_URL}/api/v1/organizations/${ctx.orgId}/projects/${project.id}/plan`,
        { data: { starts_on: startsOn, ends_on: endsOn } }
    );
    expect(response.status()).toBe(200);
    return project;
}

function waitForCells(page: Page) {
    return page.waitForResponse(
        (response) =>
            response.url().includes('/plan/cells') &&
            response.request().method() === 'PUT' &&
            response.status() === 200
    );
}

test('test that adding a person, typing a total, editing a week and undo work on the plan tab', async ({
    page,
    ctx,
}) => {
    const projectName = 'Plan Project ' + Math.floor(1 + Math.random() * 10000);
    const project = await createProjectWithWindow(ctx, projectName);

    await page.goto(PLAYWRIGHT_BASE_URL + '/projects/' + project.id);

    // Empty plan: only "Add people" works for now
    const emptyState = page.getByTestId('plan_empty_state');
    await expect(emptyState).toBeVisible();
    await emptyState.getByRole('button', { name: 'Add person' }).click();

    // Add John Doe with 40 h over the 4-week project window
    const modal = page.getByTestId('plan_add_modal');
    await modal.getByRole('radio', { name: 'John Doe' }).check();
    await modal.getByLabel('Total hours').fill('40');
    await expect(page.getByTestId('plan_add_preview')).toContainText('10 h a week for 4 weeks');
    await Promise.all([
        page.getByRole('button', { name: 'Add John Doe' }).click(),
        page.waitForResponse(
            (response) =>
                response.url().includes(`/projects/${project.id}/allocations`) &&
                response.request().method() === 'POST' &&
                response.status() === 201
        ),
    ]);

    const row = page.getByTestId('plan_line').filter({ hasText: 'John Doe' });
    const total = row.getByTestId('plan_line_total');
    const firstWeek = row.getByTestId('plan_cell').first();
    await expect(total).toHaveText('40');
    await expect(firstWeek).toHaveText('10');

    // Typing a total spreads it evenly over the line's weeks
    await total.click();
    await page.keyboard.type('80');
    await Promise.all([
        page.keyboard.press('Enter'),
        page.waitForResponse(
            (response) =>
                response.url().includes('/allocations/') &&
                response.request().method() === 'PUT' &&
                response.status() === 200
        ),
    ]);
    await expect(total).toHaveText('80');
    await expect(firstWeek).toHaveText('20');

    // Editing a week updates the total
    await firstWeek.click();
    await page.keyboard.type('5');
    await Promise.all([page.keyboard.press('Enter'), waitForCells(page)]);
    await expect(firstWeek).toHaveText('5');
    await expect(total).toHaveText('65');

    // Undo puts the week back
    await firstWeek.click();
    await Promise.all([page.keyboard.press('ControlOrMeta+z'), waitForCells(page)]);
    await expect(firstWeek).toHaveText('20');
    await expect(total).toHaveText('80');

    // The person was added to the project members as well
    await expect(page.getByTestId('project_member_table')).toContainText('John Doe');
});

test('test that a range of weeks can be filled at once and undone from the toast', async ({
    page,
    ctx,
}) => {
    const projectName = 'Plan Fill Project ' + Math.floor(1 + Math.random() * 10000);
    const project = await createProjectWithWindow(ctx, projectName);
    await ctx.request.post(
        `${PLAYWRIGHT_BASE_URL}/api/v1/organizations/${ctx.orgId}/projects/${project.id}/allocations`,
        { data: { member_id: null, role_label: 'Designer' } }
    );

    await page.goto(PLAYWRIGHT_BASE_URL + '/projects/' + project.id);
    const row = page.getByTestId('plan_line').filter({ hasText: 'Designer' });
    await expect(row.getByText('Pick a person →')).toBeVisible();

    const cells = row.getByTestId('plan_cell');
    await cells.nth(0).click();
    await cells.nth(2).click({ modifiers: ['Shift'] });
    await page.keyboard.type('6');
    await Promise.all([page.keyboard.press('Enter'), waitForCells(page)]);
    await expect(row.getByTestId('plan_line_total')).toHaveText('18');

    await Promise.all([page.getByRole('button', { name: 'Undo' }).click(), waitForCells(page)]);
    await expect(row.getByTestId('plan_line_total')).toHaveText('0');
});
