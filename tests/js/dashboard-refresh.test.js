import { test } from 'node:test';
import assert from 'node:assert/strict';
import { installDashboardRefresh } from '../../resources/js/dashboard-refresh.js';

function harness(t) {
    const keys = ['document', 'window', 'location', 'setInterval', 'fetch', 'DOMParser'];
    const originals = new Map(keys.map(key => [key, Object.getOwnPropertyDescriptor(globalThis, key)]));
    t.after(() => originals.forEach((descriptor, key) => {
        if (descriptor) Object.defineProperty(globalThis, key, descriptor);
        else delete globalThis[key];
    }));
    let tick, calls = 0, replacements = 0;
    const main = { getAttribute: () => null, querySelector: () => null, querySelectorAll: () => [], replaceChildren: () => replacements++ };
    const marker = { closest: () => main, hasAttribute: () => false, isConnected: true, textContent: 'last loaded' };
    const events = {};
    globalThis.window = { addEventListener: (name, callback) => { events[name] = callback; } };
    globalThis.document = { ...window, hidden: false, activeElement: null, querySelector: () => marker };
    globalThis.location = { href: 'https://spms.test/dashboard' };
    globalThis.setInterval = (callback, delay) => { tick = callback; assert.equal(delay, 15000); };
    globalThis.fetch = async () => { calls++; return { ok: true, redirected: false, text: async () => '<main>Updated</main>' }; };
    globalThis.DOMParser = class { parseFromString() { return { querySelector: () => ({ closest: () => ({ childNodes: ['updated'] }) }) }; } };
    installDashboardRefresh({ mutateDom: callback => callback(), destroyTree() {}, initTree() {} });
    return { tick: () => tick(), marker, main, events, calls: () => calls, replacements: () => replacements };
}

test('tracking refresh keeps filters intact and reopens only the matching assignment', async t => {
    const h = harness(t);
    h.marker.hasAttribute = () => true;
    const rows = ['plan-3', 'plan-7'].map(trackingKey => ({ dataset: { trackingKey } }));
    const replaced = [];
    h.main.querySelectorAll = () => [rows[1]];
    h.main.querySelector = selector => ({ replaceWith: () => replaced.push(selector) });
    const fresh = { querySelector: () => ({}), querySelectorAll: () => rows };
    globalThis.DOMParser = class { parseFromString() { return { querySelector: () => ({ closest: () => fresh }) }; } };
    await h.tick();
    assert.deepEqual(replaced, ['.tracking-overview', '#assignments']);
    assert.deepEqual(rows.map(row => row.open), [false, true]);
    assert.equal(h.replacements(), 0);
});

test('refreshes dashboard content without replacing the page', async t => {
    const h = harness(t);
    await h.tick();
    assert.equal(h.calls(), 1);
    assert.equal(h.replacements(), 1);
});

test('reloads the whole workspace when another tab switched offices', async t => {
    const h = harness(t);
    h.main.dataset = { workspace: '1-3-2' };
    let reloads = 0;
    location.reload = () => reloads++;
    globalThis.DOMParser = class {
        parseFromString() { return { querySelector: () => ({ closest: () => ({ dataset: { workspace: '1-4-2' } }) }) }; }
    };
    await h.tick();
    assert.equal(reloads, 1);
    assert.equal(h.replacements(), 0);
});

test('skips hidden pages and active forms but refreshes when returning or when notices arrive', async t => {
    const h = harness(t);
    document.hidden = true;
    await h.tick();
    document.hidden = false;
    h.main.querySelector = () => true;
    await h.tick();
    assert.equal(h.calls(), 0);
    h.main.querySelector = () => null;
    await h.events.visibilitychange();
    await h.events['spms:unread-changed']();
    await h.events.online();
    assert.equal(h.calls(), 3);
});

test('continues updates when navigation focuses the main region', async t => {
    const h = harness(t);
    document.activeElement = h.main;
    h.main.contains = () => true;
    await h.tick();
    assert.equal(h.calls(), 1);
    assert.equal(h.replacements(), 1);
});

test('keeps old data with a visible warning on connection failure', async t => {
    const h = harness(t);
    globalThis.fetch = async () => { throw new Error('Offline'); };
    await h.tick();
    assert.equal(h.replacements(), 0);
    assert.match(h.marker.textContent, /last loaded data/);
});

test('discards a response after navigating away', async t => {
    const h = harness(t);
    globalThis.fetch = async () => {
        location.href = 'https://spms.test/notifications';
        return { ok: true, text: async () => 'content' };
    };
    await h.tick();
    assert.equal(h.replacements(), 0);
});
