import { test } from 'node:test';
import assert from 'node:assert/strict';
import { notificationMenu } from '../../resources/js/notification-menu.js';

function harness(t) {
    const original = globalThis.document;
    const badges = [{ hidden: true }, { hidden: true }];
    const button = { isConnected: true, dataset: { url: '/notifications/recent', unreadCount: '0' },
        setAttribute(name, value) { this[name] = value; } };
    const main = { dataset: { workspace: 'user-office' }, getAttribute: () => null };
    const updates = [];
    globalThis.document = {
        hidden: false,
        querySelector: () => main,
        querySelectorAll: () => badges,
        dispatchEvent: event => updates.push(event.type),
    };
    const menu = notificationMenu();
    menu.$refs = { notificationsButton: button, newNotice: { hidden: true } };
    let tick;
    t.mock.method(globalThis, 'setInterval', (fn, ms) => {
        assert.equal(ms, 5000);
        tick = fn;
        return 22;
    });
    const stop = t.mock.method(globalThis, 'clearInterval', () => {});
    const fetch = t.mock.method(globalThis, 'fetch', async () => reply(1));
    menu.init();
    t.after(() => {
        menu.destroy();
        if (original === undefined) delete globalThis.document;
        else globalThis.document = original;
    });
    return { menu, button, badges, updates, tick, stop, fetch };
}

function reply(n, body = null, workspace = 'user-office') {
    return new Response(body, { status: body ? 200 : 204,
        headers: { 'X-SPMS-Unread': String(n), 'X-SPMS-Workspace': workspace } });
}

test('polls the unread count, updates both badges and alerts the reviewer only on increases', async t => {
    const { menu, button, badges, updates, tick, fetch } = harness(t);
    await tick();
    assert.equal(fetch.mock.calls[0].arguments[1].headers['X-SPMS-Count-Only'], '1');
    assert.deepEqual(badges.map(b => [b.hidden, b.textContent]), [[false, '1'], [false, '1']]);
    assert.equal(button['aria-label'], 'Notifications, 1 unread');
    assert.equal(menu.$refs.newNotice.hidden, false);
    await tick();
    assert.deepEqual(updates, ['spms:unread-changed']);
    fetch.mock.mockImplementation(async () => reply(0));
    await tick();
    assert.ok(badges.every(b => b.hidden));
    assert.equal(menu.$refs.newNotice.hidden, true);
    assert.equal(updates.length, 2);
});

test('open bell refreshes its contents, rejects a different workspace and recovers', async t => {
    const { menu, tick, updates, fetch } = harness(t);
    menu.notificationsOpen = true;
    fetch.mock.mockImplementationOnce(async () => reply(2, 'Other office', 'other'));
    await tick();
    assert.equal(menu.notificationsError, true);
    assert.equal(menu.notificationsHtml, '');
    assert.equal(updates.length, 0);
    fetch.mock.mockImplementationOnce(async () => reply(2, 'IPCR report submitted'));
    await tick();
    assert.equal(fetch.mock.calls[1].arguments[1].headers['X-SPMS-Count-Only'], undefined);
    assert.equal(menu.notificationsError, false);
    assert.equal(menu.notificationsHtml, 'IPCR report submitted');
    assert.equal(menu.$refs.newNotice.hidden, true);
});

test('skips hidden tabs and overlapping polls, cancels requests on navigation', async t => {
    const { menu, tick, stop, fetch, button, updates } = harness(t);
    document.hidden = true;
    await tick();
    assert.equal(fetch.mock.callCount(), 0);
    document.hidden = false;
    let finish;
    fetch.mock.mockImplementation(() => new Promise(resolve => { finish = resolve; }));
    const pending = tick();
    await tick();
    assert.equal(fetch.mock.callCount(), 1);
    menu.destroy();
    assert.equal(stop.mock.calls[0].arguments[0], 22);
    assert.equal(fetch.mock.calls[0].arguments[1].signal.aborted, true);
    button.isConnected = false;
    finish(reply(4));
    await pending;
    assert.equal(updates.length, 0);
});
