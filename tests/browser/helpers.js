const base = require('@playwright/test');

const PASSWORD = 'wheelform-test-1';

async function token(page) {
    const response = await page.request.get('/admin/actions/users/session-info', { headers: { Accept: 'application/json' } });
    return { Accept: 'application/json', 'X-CSRF-Token': (await response.json()).csrfTokenValue };
}

const test = base.test.extend({
    // One login per worker, Craft limits login attempts
    session: [async ({ browser }, use, workerInfo) => {
        const context = await browser.newContext({ baseURL: workerInfo.project.use.baseURL });
        const page = await context.newPage();
        await page.goto('/admin/login');
        const response = await page.request.post('/admin/actions/users/login', {
            headers: await token(page),
            form: { loginName: 'admin', password: PASSWORD },
        });
        base.expect(response.status()).toBe(200);
        await use(await context.storageState());
        await context.close();
    }, { scope: 'worker' }],

    storageState: ({ session }, use) => use(session),

    /** Fails the test on JavaScript errors */
    page: async ({ page }, use) => {
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));
        page.on('dialog', (dialog) => dialog.accept());
        await use(page);
        base.expect(errors).toEqual([]);
    },
});

async function createForm(page, fields = [], attributes = {}) {
    const response = await page.request.post('/admin/wheelform/form/save', {
        headers: await token(page),
        data: {
            id: null, name: 'Browser Form', to_email: 'owner@example.com', active: 1, send_email: 0, recaptcha: 0, save_entry: 1, options: {},
            fields: fields.map((field, i) => ({ type: 'text', required: 0, index_view: 1, active: 1, order: i + 1, options: {}, ...field })),
            ...attributes,
        },
    });
    const result = await response.json();
    base.expect(result, JSON.stringify(result).slice(0, 300)).toMatchObject({ success: true });
    return result.form_id;
}

async function deleteForm(page, id) {
    await page.request.post('/admin/wheelform/form/delete', { headers: await token(page), data: { id } });
}

async function loadForm(page, id) {
    const response = await page.request.get(`/admin?action=wheelform/form/get-settings&form_id=${id}`, { headers: { Accept: 'application/json' } });
    return response.json();
}

module.exports = { test, expect: base.expect, createForm, deleteForm, loadForm };
