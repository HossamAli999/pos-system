// End-to-end tests (tests/e2e). Expects the app running at E2E_BASE_URL
// (default http://127.0.0.1:8000) with DummyBusinessSeeder data loaded:
//   php artisan serve &  then  npx playwright test
const { defineConfig } = require('@playwright/test');

module.exports = defineConfig({
    testDir: './tests/e2e',
    timeout: 90 * 1000,
    retries: process.env.CI ? 1 : 0,
    reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
    use: {
        baseURL: process.env.E2E_BASE_URL || 'http://127.0.0.1:8000',
        viewport: { width: 1366, height: 860 },
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        // a preinstalled Chromium (e.g. /opt/pw-browsers/chromium) can be used instead of `playwright install`
        launchOptions: process.env.E2E_CHROMIUM ? { executablePath: process.env.E2E_CHROMIUM } : {},
    },
});
