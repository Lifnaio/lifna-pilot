import { expect, test } from '@playwright/test';

const noSidewaysScroll = async (page) => expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);

test('a Jira project is found by typing, and one already connected can\'t be chosen again', async ({ page }) => {
    await page.goto('/settings/jira');
    await expect(page.locator('#routing')).not.toHaveAttribute('open');
    await page.getByRole('button', { name: 'Connect a Jira project' }).click();
    const box = page.getByRole('combobox', { name: 'Jira project' });

    await box.fill('fern');
    const connected = page.getByRole('option', { name: /Fernhill Pottery/ });
    await expect(connected).toContainText('Already connected');
    await expect(connected).toHaveAttribute('aria-disabled', 'true');

    await box.fill('kiln');
    await page.getByRole('option', { name: /The Kiln Studio/ }).click();
    await expect(page.locator('[data-new-link] input[type="hidden"][name$="[key]"]')).toHaveValue('KILN');
    await noSidewaysScroll(page);
});

test('each Jira project opens on its own page with the rarer choices folded', async ({ page }) => {
    await page.goto('/settings/jira');
    const row = page.locator('[data-jira-route="FERN"]');
    await expect(row).toContainText('fernhill/fernhill-drupal');
    await row.getByRole('link').click();
    await expect(page.getByRole('heading', { level: 1 })).toContainText('Fernhill Pottery');
    await expect(page.locator('[data-followed-workflow]')).toContainText('Follows the');
    await expect(page.locator('#advanced')).not.toHaveAttribute('open');
    await noSidewaysScroll(page);
});

test('one stage of a workflow is changed from the summary and taken straight to the check', async ({ page }) => {
    await page.goto('/settings/workflows/1');
    await page.getByRole('link', { name: 'Edit Plan approval' }).click();
    await expect(page.locator('[data-step-panel]:visible')).toHaveCount(1);
    await expect(page.locator('[data-step-panel="plan"]')).toBeVisible();
    await expect(page.locator('[data-review]')).toBeHidden();

    await page.locator('[name="plan_approvals"][value="2"]').check({ force: true });
    await page.locator('[data-review]').click();
    await expect(page.locator('[data-step-panel="check"]')).toBeVisible();
    await expect(page.locator('[data-workflow-publish]')).toBeVisible();
    await noSidewaysScroll(page);
});

test('what happens to Jira tickets is one step, a line for each moment', async ({ page }) => {
    await page.goto('/settings/workflows/1/edit#step-jira');
    const moment = page.locator('[data-jira-event="picked_up"]');
    await expect(moment.locator('[data-jira-answer]')).toContainText('Moves to');
    await expect(moment.locator('select').first()).toBeHidden();
    await moment.locator('summary').first().click();
    await expect(moment.locator('select').locator('visible=true').first()).toBeVisible();
    await noSidewaysScroll(page);
});
