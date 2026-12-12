const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { chromium } = process.env.RFC_BROWSER_TEST_NODE_MODULES
    ? require(path.join(process.env.RFC_BROWSER_TEST_NODE_MODULES, 'playwright'))
    : require('playwright');

const root = path.join(__dirname, '../..');
const source = fs.readFileSync(path.join(root, 'resources/views/layouts/partials/admin-notification-live.blade.php'), 'utf8');
const script = source.match(/<script[^>]*>([\s\S]*?)<\/script>/)[1];

test('Two open RFC dashboards refresh shared requests and individual unread counters together', async t => {
    const browser = await chromium.launch({ channel: process.env.RFC_BROWSER_TEST_CHANNEL || 'chrome' });
    t.after(() => browser.close());
    let registrations = 0, applications = 0, scouting = 0;
    const errors = [];

    async function dashboard(id) {
        const page = await browser.newPage();
        page.setDefaultTimeout(4000);
        page.on('pageerror', error => errors.push(error.message));
        await page.clock.install();
        const state = { unread: 0, inbox: 0, reads: 0, polls: 0, viewer: id + ':1', page };
        await page.route('**/*', async route => {
            const request = route.request();
            switch (new URL(request.url()).pathname) {
                case '/':
                    return route.fulfill({ contentType: 'text/html', body: `
                        <html dir="rtl"><head><meta name="csrf-token" content="fixture"></head><body>
                        <style>.d-none {display:none}</style>
                        <input value="unsaved">
                        <a data-sidebar-link="registrations">الجهات</a>
                        <a data-sidebar-link="applications">طلبات الإنتاج</a>
                        <a data-sidebar-link="scouting_requests">طلبات الاستقصاء</a>
                        <a data-sidebar-link="contact_center">مركز التواصل</a>
                        <div class="dropdown">
                            <button data-bs-toggle="dropdown" data-notification-trigger data-viewer="${id}:1"
                                data-summary-url="/summary" data-read-url="/read">Notifications
                                <span class="d-none" data-notification-count></span>
                            </button>
                            <div class="dropdown-menu"><div class="all-notification"></div></div>
                        </div></body></html>` });
                case '/summary':
                    state.polls++;
                    return route.fulfill({ json: {
                        viewer: state.viewer, unread: state.unread, registrations,
                        applications, scouting_requests: scouting, contact_center: state.inbox,
                        items: '<a href="/review">Alert ' + state.polls + '</a>',
                    } });
                case '/read':
                    assert.equal(request.method(), 'POST');
                    assert.equal(request.headers()['x-csrf-token'], 'fixture');
                    assert.equal(request.headers()['x-unread-count'], String(state.unread));
                    state.reads++;
                    state.unread = state.inbox = 0;
                    return route.fulfill({ json: { unread_count: 0 } });
                default:
                    return route.abort();
            }
        });
        await page.goto('https://rfc.test/');
        await page.addScriptTag({ path: path.join(root, 'public/js/libs.min.js') });
        await page.addScriptTag({ content: script });
        await page.locator('input').fill('Editing');
        return state;
    }

    const first = await dashboard(1);
    const second = await dashboard(2);
    const bell = '[data-notification-count]';
    const pill = '[data-sidebar-counter="registrations"]';
    const production = '[data-sidebar-counter="applications"]';
    const scouts = '[data-sidebar-counter="scouting_requests"]';
    const inbox = '[data-sidebar-counter="contact_center"]';
    registrations = second.unread = first.inbox = 1;
    first.unread = 2;
    applications = 4;
    scouting = 3;
    for (const user of [first, second]) {
        await user.page.clock.fastForward(15001);
        await user.page.locator(pill).waitFor();
        assert.equal(await user.page.locator(pill).innerText(), '1');
        assert.equal(await user.page.locator(bell).innerText(), String(user.unread));
        assert.equal(await user.page.locator(production).innerText(), '4');
        assert.equal(await user.page.locator(scouts).innerText(), '3');
        assert.equal(await user.page.locator(inbox).count(), user.inbox);
        assert.equal(user.polls, 1);
        assert.equal(await user.page.locator('.all-notification a').innerText(), 'Alert 1');
        assert.equal(user.reads, 0);
    }

    await first.page.locator('button').click();
    await first.page.locator(bell).waitFor({ state: 'hidden' });
    assert.equal(first.reads, 1);
    assert.equal(await first.page.locator(inbox).count(), 0);
    assert.equal(await first.page.locator(production).innerText(), '4');
    assert.equal(await first.page.locator(pill).innerText(), '1');
    await first.page.locator('button').click();
    registrations = scouting = 0;
    applications = 5;
    second.inbox = second.unread = 3;
    first.unread = 2;
    for (const user of [first, second]) {
        await user.page.clock.fastForward(15001);
        await user.page.locator(pill).waitFor({ state: 'detached' });
        assert.equal(await user.page.locator(scouts).count(), 0);
        assert.equal(await user.page.locator(production).innerText(), '5');
        assert.equal(await user.page.locator(bell).innerText(), String(user.unread));
        assert.equal(await user.page.locator('input').inputValue(), 'Editing');
    }
    assert.equal(await second.page.locator(inbox).innerText(), '3');
    applications = 0;
    await first.page.locator('button').click();
    await first.page.locator(bell).waitFor({ state: 'hidden' });
    assert.equal(first.reads, 2);
    assert.equal(await first.page.locator('[data-sidebar-counter]').count(), 0);
    assert.equal(second.reads, 0);
    second.viewer = '3:1';
    await second.page.clock.fastForward(15001);
    await second.page.locator(bell).waitFor({ state: 'hidden' });
    assert.equal(await second.page.locator('.all-notification').textContent(), '');
    assert.equal(await second.page.locator('[data-sidebar-counter]').count(), 0);
    const polls = second.polls;
    await second.page.clock.fastForward(60000);
    assert.equal(second.polls, polls);
    assert.deepEqual(errors, []);
});
