const { defineConfig } = require('@playwright/test');

module.exports = defineConfig({
    testDir: __dirname,
    outputDir: process.env.PLAYWRIGHT_OUTPUT || undefined,
    timeout: 30000,
    workers: 3,
    fullyParallel: true,
    reporter: 'list',
    use: {
        baseURL: process.env.SITE_URL || 'http://127.0.0.1:8899',
        viewport: { width: 1300, height: 900 },
    },
});
