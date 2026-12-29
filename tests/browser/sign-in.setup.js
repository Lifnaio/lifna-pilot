import { expect, test as setup } from '@playwright/test';

// Once for every test: signing in again and again reaches the sign-in limit.
setup('sign in as the demo owner', async ({ page }) => {
    await page.goto('/login');
    await page.locator('[name=email]').fill('chris@demo.lifna.test');
    await page.locator('[name=password]').fill('browser-tests-only');
    await page.locator('[name=password]').press('Enter');
    await expect(page.getByRole('heading', { level: 1, name: 'Overview' })).toBeVisible();
    await page.context().storageState({ path: 'storage/framework/testing/browser-session.json' });
});
