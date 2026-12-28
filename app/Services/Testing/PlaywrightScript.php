<?php

namespace App\Services\Testing;

/**
 * Writes a journey as the Playwright test that would go in the repository, so people review the code itself. Pilot only
 * ever shows it: nothing here, or anywhere in the web application, runs it.
 */
final class PlaywrightScript
{
    /** @param array<string, mixed> $journey as Journey::toForm() gives it */
    public static function for(array $journey): string
    {
        $q = self::quote(...);
        $use = array_filter([
            $journey['browser'] === 'chromium' ? null : '  browserName: '.$q($journey['browser']).',',
            '  viewport: '.['desktop' => '{ width: 1280, height: 800 }', 'tablet' => '{ width: 820, height: 1180 }', 'phone' => '{ width: 390, height: 844 }'][$journey['viewport']].',',
            // The saved sign-in is made by CI from its own secrets, so no password is ever written in a test.
            $journey['account'] === 'none' ? null : '  storageState: process.env.PLAYWRIGHT_STATE_'.strtoupper($journey['account']).',',
        ]);

        $lines = ["import { test, expect } from '@playwright/test';", '', 'test.use({', ...$use, '});', '',
            'test('.$q($journey['name']).', async ({ page }) => {', '  test.setTimeout('.((int) $journey['timeout'] * 1000).');', '  await page.goto('.$q($journey['path']).');'];

        foreach ($journey['steps'] as $step) {
            $target = $q($step['target']);
            $lines[] = '  '.match ($step['action']) {
                'fill' => "await page.getByLabel({$target}).fill({$q($step['value'])});",
                'select' => "await page.getByLabel({$target}).selectOption({ label: {$q($step['value'])} });",
                'visit' => "await page.goto({$target});",
                'wait' => "await page.getByText({$target}).waitFor();",
                default => "await page.getByRole('button', { name: {$target} }).or(page.getByRole('link', { name: {$target} })).first().click();",
            };
        }

        $lines[] = '';

        foreach ($journey['checks'] as $check) {
            $value = $q($check['value']);
            $lines[] = '  '.match ($check['kind']) {
                'no-text' => "await expect(page.getByText({$value})).toHaveCount(0);",
                'url' => "expect(page.url()).toContain({$value});",
                'enabled' => "await expect(page.getByRole('button', { name: {$value} })).toBeEnabled();",
                default => "await expect(page.getByText({$value}).first()).toBeVisible();",
            };
        }

        return implode("\n", [...$lines, '});'])."\n";
    }

    /** A JavaScript string that can't be closed early: JSON's escaping, plus the two line separators it leaves alone. */
    private static function quote(string $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return "'".str_replace("'", "\\'", str_replace('\\"', '"', substr($json, 1, -1)))."'";
    }
}
