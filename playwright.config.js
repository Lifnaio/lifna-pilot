import { defineConfig, devices } from '@playwright/test';

// Pilot in demo mode on a throwaway SQLite database, so every integration is simulated and nothing outside is reached.
const port = Number(process.env.PILOT_BROWSER_PORT ?? 8099);
const baseURL = `http://127.0.0.1:${port}`;
const env = {
    APP_ENV: 'preview',
    APP_URL: baseURL,
    APP_KEY: 'base64:cGlsb3QtYnJvd3Nlci10ZXN0cy1vbmx5LWtleS0zMmI=',
    DB_CONNECTION: 'sqlite',
    DB_DATABASE: `${import.meta.dirname}/storage/framework/testing/browser.sqlite`,
    CACHE_STORE: 'database',
    SESSION_DRIVER: 'database',
    MAIL_MAILER: 'array',
    PILOT_DEMO: 'true',
    PILOT_DEMO_PASSWORD: 'browser-tests-only',
    PHP_CLI_SERVER_WORKERS: '4',
};

export default defineConfig({
    testDir: 'tests/browser',
    outputDir: 'storage/framework/testing/browser-results',
    fullyParallel: true,
    forbidOnly: !!process.env.CI,
    workers: 2,
    reporter: process.env.CI ? [['list'], ['github']] : 'list',
    use: { baseURL, trace: 'off', screenshot: 'only-on-failure' },
    webServer: {
        command: 'sh tests/browser/serve.sh',
        url: `${baseURL}/up`,
        env: { ...env, PILOT_BROWSER_PORT: String(port) },
        timeout: 180_000,
    },
    projects: [
        { name: 'sign-in', testMatch: 'sign-in.setup.js' },
        ...[
            ['desktop', 1440, 900],
            ['laptop', 1024, 768],
            ['tablet', 768, 1024],
            ['phone', 390, 844],
        ].map(([name, width, height]) => ({
            name,
            dependencies: ['sign-in'],
            use: { ...devices['Desktop Chrome'], viewport: { width, height }, hasTouch: width < 1024, storageState: 'storage/framework/testing/browser-session.json' },
        })),
    ],
});
