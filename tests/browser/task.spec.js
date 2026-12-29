import { expect, test } from '@playwright/test';

// The demo task whose design in Figma changed between its plan's versions.
const task = '/projects/1/tasks/21';

const noSidewaysScroll = async (page) => expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);

async function openDesigns(page) {
    await page.goto(task);
    await page.locator('[data-plan-design]').first().evaluate((details) => { details.open = true; });
    const pictures = page.locator('[data-plan-design] [data-design-thumb]');
    // Pictures load as they scroll into view.
    for (const picture of await pictures.all()) await picture.evaluate((image) => { image.loading = 'eager'; });
    return pictures;
}

test('every version of a plan shows the design it was written from', async ({ page }) => {
    const pictures = await openDesigns(page);
    expect(await pictures.count()).toBeGreaterThan(1);
    await expect.poll(() => pictures.evaluateAll((images) => images.every((image) => image.complete && image.naturalWidth > 0))).toBe(true);
    await expect(page.locator('[data-plan-design]').getByText('Saved picture not available').locator('visible=true')).toHaveCount(0);
    await noSidewaysScroll(page);
});

test('a saved design picture that has gone says so, and the other versions still show', async ({ page }) => {
    await openDesigns(page);
    const sources = await page.locator('[data-plan-design] [data-design-thumb]').evaluateAll((images) => images.map((image) => new URL(image.src).pathname));
    await page.route((url) => url.pathname === sources[0], (route) => route.fulfill({ status: 404 }));
    const pictures = await openDesigns(page);
    await expect(page.locator('[data-plan-design]').getByText('Saved picture not available').locator('visible=true').first()).toBeVisible();
    await expect.poll(() => pictures.evaluateAll((images, gone) => images.filter((image) => new URL(image.src).pathname !== gone).every((image) => image.naturalWidth > 0), sources[0])).toBe(true);
});

test('files, screenshots, mentions, people and the model are in the message box on every size', async ({ page }) => {
    await page.goto(task);
    const more = page.locator('[data-composer-more]');
    const panel = page.locator('[data-composer-panel]');
    if (page.viewportSize().width < 640) {
        await expect(panel).toBeHidden();
        await more.click();
        await expect(more).toHaveAttribute('aria-expanded', 'true');
    } else {
        await expect(more).toBeHidden();
    }
    for (const name of [/^Attach a file/, /^Add a screenshot/, /^Mention/, /^Add person/]) {
        await expect(panel.getByText(name).first()).toBeAttached();
    }
    for (const tool of await panel.locator('.composer-tool').locator('visible=true').all()) await expect(tool).toBeInViewport({ ratio: 1 });
    await noSidewaysScroll(page);

    if (page.viewportSize().width < 640) {
        await page.keyboard.press('Escape');
        await expect(panel).toBeHidden();
        await expect(more).toBeFocused();
    }
});
