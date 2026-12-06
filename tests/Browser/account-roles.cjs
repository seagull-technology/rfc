const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { chromium } = process.env.RFC_BROWSER_TEST_NODE_MODULES
    ? require(path.join(process.env.RFC_BROWSER_TEST_NODE_MODULES, 'playwright'))
    : require('playwright');
const root = path.join(__dirname, '../..');
const source = fs.readFileSync(path.join(root, 'resources/views/admin/users/partials/role-picker-script.blade.php'), 'utf8');
const script = source.match(/<script[^>]*>([\s\S]*?)<\/script>/)[1]
    .replace("@json(collect(old('roles', []))->filter()->values()->all())", '["rfc_admin","unexpected"]')
    .replace('@json($roleLabels)', '{"rfc_admin":"مدير الهيئة"}')
    .replace("@json(__('app.admin.users.choose_entity_first'))", '"Choose an entity"');

for (const enhanced of [true, false]) {
    test(`Account roles follow the entity before submission (${enhanced ? 'Select2' : 'native'})`, async t => {
        const browser = await chromium.launch({ channel: process.env.RFC_BROWSER_TEST_CHANNEL || 'chrome' });
        t.after(() => browser.close());
        const page = await browser.newPage();
        await page.route('**/*', route => route.abort());
        await page.setContent(`<html dir="rtl"><body>
            <select class="select2-basic-single" id="entity_id">
                <option value="">Choose an entity</option>
                <option value="1" data-roles="rfc_admin,rfc_reviewer" selected>RFC</option>
                <option value="2" data-roles="authority_reviewer">Partner</option>
                <option value="3" data-roles="authority_reviewer">Other partner</option>
            </select>
            <div data-role-picker-field>
                <select id="roles" class="select2-basic-multiple" multiple required disabled></select>
            </div>
        </body></html>`);
        if (enhanced) {
            for (const asset of ['libs.min.js', 'external.min.js', 'select2.js']) {
                await page.addScriptTag({ path: path.join(root, 'public/js', asset) });
            }
        }
        await page.addScriptTag({ content: script });
        await page.evaluate(() => document.dispatchEvent(new Event('DOMContentLoaded')));
        const roles = page.locator('#roles');
        const selected = () => roles.evaluate(e => Array.from(e.selectedOptions, o => o.value));
        const choose = async label => {
            if (enhanced) {
                await page.locator('#entity_id + .select2 .select2-selection').click();
                await page.locator('.select2-results').getByText(label, { exact: true }).click();
            } else {
                await page.selectOption('#entity_id', { label });
            }
        };
        // Validation rerenders retain only permitted choices.
        assert.deepEqual(await selected(), ['rfc_admin']);
        await choose('Choose an entity');
        assert.ok(await roles.isDisabled());
        await choose('RFC');
        assert.ok(await roles.isEnabled());
        assert.deepEqual(await roles.locator('option').allTextContents(), ['مدير الهيئة', 'rfc_reviewer']);
        assert.deepEqual(await selected(), []);
        await choose('Partner');
        assert.deepEqual(await roles.locator('option').allTextContents(), ['authority_reviewer']);
        await roles.selectOption('authority_reviewer', { force: true });
        await choose('Other partner');
        assert.deepEqual(await selected(), []);
    });
}
