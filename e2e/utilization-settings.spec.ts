import { expect } from '@playwright/test';
import { PLAYWRIGHT_BASE_URL } from '../playwright/config';
import { test } from '../playwright/fixtures';
import { createProjectViaApi } from './utils/api';

test('test that a utilization target default can be added and edited on the organization settings page', async ({
    page,
    ctx,
}) => {
    await page.goto(PLAYWRIGHT_BASE_URL + '/organizations/' + ctx.orgId);

    const card = page.getByTestId('utilization_targets_card');
    await expect(card).toBeVisible({ timeout: 10000 });

    // "Job titles" is the default kind
    await card.getByLabel('Name', { exact: true }).fill('Designer');
    await card.getByLabel('Target (%)').fill('80');
    await Promise.all([
        card.getByRole('button', { name: 'Add target' }).click(),
        page.waitForResponse(
            (response) =>
                response.url().includes('/utilization-target-defaults') &&
                response.request().method() === 'POST' &&
                response.status() === 201
        ),
    ]);

    const row = card.getByTestId('utilization_target_default_row').filter({ hasText: 'Designer' });
    await expect(row.getByTestId('utilization_target_default_value')).toHaveText('80%');

    // Edit the target inline
    await row.getByRole('button', { name: 'Edit target Designer' }).click();
    await card.getByLabel('Target of Designer').fill('85');
    await Promise.all([
        card.getByRole('button', { name: 'Save target' }).click(),
        page.waitForResponse(
            (response) =>
                response.url().includes('/utilization-target-defaults/') &&
                response.request().method() === 'PUT' &&
                response.status() === 200
        ),
    ]);
    await expect(
        card
            .getByTestId('utilization_target_default_row')
            .filter({ hasText: 'Designer' })
            .getByTestId('utilization_target_default_value')
    ).toHaveText('85%');

    // Turn on the weekly utilization email
    await Promise.all([
        card.getByLabel('Weekly utilization email').check(),
        page.waitForResponse(
            async (response) =>
                response.url().includes(`/organizations/${ctx.orgId}`) &&
                response.request().method() === 'PUT' &&
                response.status() === 200 &&
                (await response.json()).data.utilization_digest_enabled === true
        ),
    ]);
});

test('test that a project can be marked as internal work in the edit modal', async ({
    page,
    ctx,
}) => {
    const projectName = 'Internal Project ' + Math.floor(1 + Math.random() * 10000);
    await createProjectViaApi(ctx, { name: projectName });

    await page.goto(PLAYWRIGHT_BASE_URL + '/projects');
    const projectRow = page.getByRole('row').filter({ hasText: projectName });
    await expect(projectRow).toBeVisible({ timeout: 10000 });
    await expect(projectRow.getByTestId('project_internal_chip')).not.toBeVisible();

    await projectRow.getByRole('button').click();
    await page.getByRole('menuitem').getByText('Edit').first().click();
    await expect(page.getByRole('dialog')).toBeVisible();

    await page.getByRole('dialog').getByLabel('Internal work').check();
    await Promise.all([
        page.getByRole('button', { name: 'Update Project' }).click(),
        page.waitForResponse(
            async (response) =>
                response.url().includes('/projects/') &&
                response.request().method() === 'PUT' &&
                response.status() === 200 &&
                (await response.json()).data.is_internal === true
        ),
    ]);

    await expect(projectRow.getByTestId('project_internal_chip')).toBeVisible();
});
