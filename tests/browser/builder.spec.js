const { test, expect, createForm, deleteForm, loadForm } = require('./helpers');

const fieldRows = (page) => page.locator('#wheelform-app .wheelform-field');

async function openFields(page, id) {
    await page.goto(`/admin/wheelform/form/edit/${id}`);
    await expect(page.locator('#wheelform-app button.submit')).toBeEnabled();
    await page.locator('#wheelform-app nav a').nth(1).click();
}

async function save(page) {
    const response = page.waitForResponse((r) => r.url().includes('form/save'));
    await page.locator('#wheelform-app button.submit').click();
    return (await response).json();
}

async function dragIn(page, type) {
    const count = await fieldRows(page).count();
    const from = await page.locator('.field-type', { hasText: new RegExp(`^\\s*${type}\\s*$`) }).boundingBox();
    const to = await page.locator('#wheelform-app .field-container').first().boundingBox();
    await page.mouse.move(from.x + 20, from.y + 10);
    await page.mouse.down();
    await page.mouse.move(to.x + 60, to.y + 20, { steps: 12 });
    await page.mouse.move(to.x + 62, to.y + 24, { steps: 4 });
    await page.waitForTimeout(200);
    await page.mouse.up();
    await expect(fieldRows(page)).toHaveCount(count + 1);
}

test('saving twice does not duplicate new fields', async ({ page }) => {
    const id = await createForm(page, [{ name: 'first' }]);
    await openFields(page, id);
    await dragIn(page, 'Text');

    expect((await save(page)).success).toBe(true);
    await expect(page.locator('.toast-success')).toBeVisible();
    await expect(page.locator('#wheelform-app button.submit')).toBeEnabled();
    const ids = (await loadForm(page, id)).fields.map((f) => f.id);
    expect(ids).toHaveLength(2);
    expect((await save(page)).success).toBe(true);
    expect((await loadForm(page, id)).fields.map((f) => f.id)).toEqual(ids);

    await openFields(page, id);
    await expect(fieldRows(page)).toHaveCount(2);
    await deleteForm(page, id);
});

test('invalid names are shown on the field and nothing is saved', async ({ page }) => {
    const id = await createForm(page, [{ name: 'first' }, { name: 'second' }]);
    await openFields(page, id);
    await fieldRows(page).nth(1).locator('.field-details a').click();
    const input = fieldRows(page).nth(1).locator('input[type=text]').first();

    // Typing through the name of another field, and back to the own name, is fine
    await input.fill('first');
    await expect(fieldRows(page).nth(1)).toContainText('Name is not unique');
    await input.fill('second');
    await expect(fieldRows(page).nth(1)).not.toContainText('Name is not unique');

    await input.fill('with space');
    const result = await save(page);
    expect(result.success).toBe(false);
    await expect(page.locator('.toast-error')).toBeVisible();
    await expect(fieldRows(page).nth(1).getByText(/Name can only have/)).toBeVisible();
    expect((await loadForm(page, id)).fields.map((f) => f.name)).toEqual(['first', 'second']);
    await deleteForm(page, id);
});

test('options keep leading zeros', async ({ page }) => {
    const id = await createForm(page, [{ name: 'size', type: 'select', options: { items: ['0123', '1e5'] } }]);
    await openFields(page, id);
    await fieldRows(page).first().locator('.field-details a').click();
    await expect(page.locator('.list-wrapper-item')).toHaveText([/0123/, /1e5/]);
    await save(page);
    expect((await loadForm(page, id)).fields[0].options.items).toEqual(['0123', '1e5']);
    await deleteForm(page, id);
});

test('a failed request is reported', async ({ page }) => {
    const id = await createForm(page, [{ name: 'first' }]);
    await openFields(page, id);
    await page.route('**/form/save*', (route) => route.abort());
    await page.locator('#wheelform-app button.submit').click();
    await expect(page.locator('.toast-error')).toBeVisible();
    await expect(page.locator('#wheelform-app button.submit')).toBeEnabled();
    await deleteForm(page, id);
});

test('new form, then delete it', async ({ page }) => {
    await page.goto('/admin/wheelform/form/new');
    await page.locator('#wheelform-app nav a').nth(1).click();
    await dragIn(page, 'Email');
    await page.locator('#wheelform-app nav a').nth(0).click();
    const inputs = page.locator('#wheelform-app input[type=text]:visible');
    await inputs.nth(0).fill('From the browser');
    await inputs.nth(1).fill('owner@example.com');
    const result = await save(page);
    expect(result.success).toBe(true);
    await page.locator('#wheelform-app .action-buttons .form-field-rm').click();
    await expect(page).toHaveURL(/\/admin\/wheelform\/?\??$/);
});
