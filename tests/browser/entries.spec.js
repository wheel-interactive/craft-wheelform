const { test, expect, createForm, deleteForm } = require('./helpers');

test('submit a form, select and open its entry', async ({ page }) => {
    const id = await createForm(page, [{ name: 'fullname' }]);
    await page.goto(`/wf-test?form=${id}`);
    await page.locator('[name=fullname]').fill('Ann');
    await page.getByRole('button', { name: 'Go' }).click();
    await expect(page.locator('body')).toContainText('DONE id=');

    await page.goto(`/admin/wheelform/form/${id}/entries`);
    await expect(page.locator('#wheelform-entries-table tbody tr')).toHaveCount(1);
    await page.locator('#wheelform-entries-table th.checkbox-cell .checkbox').click();
    await expect(page.locator('#wheelform-entries-table td input.checkbox:checked')).toHaveCount(1);
    await page.locator('.view-message a').click();
    await expect(page.locator('body')).toContainText('Ann');
    await deleteForm(page, id);
});
