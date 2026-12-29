import { expect, test } from '@playwright/test';

const narrow = (page) => page.viewportSize().width < 1024;
const sidebar = (page) => page.locator('#sidebar');
const task = '/projects/1/tasks/21';

// Below 1024px the sidebar is a menu that opens over the page.
async function openSidebar(page) {
    if (narrow(page)) {
        await page.getByRole('button', { name: 'Open menu' }).click();
        // Still sliding in, it would close a menu opened inside it.
        await expect.poll(async () => (await sidebar(page).boundingBox()).x).toBe(0);
    }
    await expect(sidebar(page).getByRole('link', { name: 'Overview' })).toBeVisible();
}

test('every main page opens from the sidebar, marks itself there and fits the window', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto('/');

    for (const name of ['Needs you', 'All tasks', 'Tickets', 'Repositories', 'Radar', 'Overview']) {
        await openSidebar(page);
        await sidebar(page).locator('[data-sidebar-pages]').getByRole('link', { name }).click();
        await expect(page.locator('[data-sidebar-pages] [aria-current="page"]')).toContainText(name);
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth), `${name} scrolls sideways`).toBeLessThanOrEqual(0);
    }
    expect(errors).toEqual([]);
});

test('the task list is beside a task and nowhere else', async ({ page }) => {
    for (const [path, listed] of [['/', false], ['/tasks?scope=all', false], ['/projects/1/tickets', false], ['/repositories', false], ['/radar', false], [task, true]]) {
        await page.goto(path);
        await openSidebar(page);
        await expect(sidebar(page).getByRole('heading', { name: 'Active tasks' })).toHaveCount(listed ? 1 : 0);
    }
});

test('a folded task group stays folded on the next task', async ({ page }) => {
    await page.goto(task);
    await openSidebar(page);
    const group = sidebar(page).locator('[data-task-group="you"]');
    await expect(group).toHaveAttribute('open', '');
    await group.locator('summary').click();
    await expect(group).not.toHaveAttribute('open');

    await page.goto('/projects/1/tasks/20');
    await openSidebar(page);
    await expect(sidebar(page).locator('[data-task-group="you"]')).not.toHaveAttribute('open');
});

test('the theme changes from the account menu, by keyboard alone', async ({ page }) => {
    await page.emulateMedia({ colorScheme: 'light' });
    await page.goto('/repositories');
    await openSidebar(page);
    await page.locator('#account-menu-button').focus();
    await page.keyboard.press('Enter');
    // Sign out is last, with the three themes above it.
    await page.keyboard.press('End');
    await expect(page.getByRole('menuitem', { name: 'Sign out' })).toBeFocused();
    await page.keyboard.press('ArrowUp');
    await page.keyboard.press('ArrowUp');
    await expect(page.getByRole('menuitemradio', { name: 'Dark theme' })).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');

    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
});

test('the collapsed sidebar keeps every page, and marks that something needs you', async ({ page }) => {
    test.skip(narrow(page), 'The sidebar only collapses at 1024px and wider.');
    await page.goto(task);
    await sidebar(page).locator('[data-sidebar-tools] button').click();
    await expect(sidebar(page)).toHaveAttribute('data-collapsed', 'true');
    await expect(sidebar(page).getByRole('heading', { name: 'Active tasks' })).toBeHidden();
    for (const name of ['Overview', 'Needs you', 'All tasks', 'Tickets', 'Repositories', 'Radar']) {
        await expect(sidebar(page).locator('[data-sidebar-pages]').getByRole('link', { name })).toBeVisible();
    }
    const mark = await sidebar(page).locator('[data-rail-alert]').evaluate((link) => getComputedStyle(link, '::after').width);
    expect(mark).toBe('8px');
});
