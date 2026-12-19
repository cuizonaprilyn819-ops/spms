import { test } from 'node:test';
import assert from 'node:assert/strict';
import { aiChat } from '../../resources/js/ai-chat.js';

function widget(userId) {
    const component = aiChat();
    const watchers = new Map();
    component.$root = { dataset: { endpoint: 'https://spms.test/assistant/chat', userId } };
    component.$el = { dataset: {} };
    component.$refs = { input: { focus() {} }, launcher: { focus() {} }, messages: { scrollTop: 0, scrollHeight: 100 } };
    component.$nextTick = callback => callback();
    component.$watch = (key, callback) => watchers.set(key, callback);
    const state = new Proxy(component, {
        set(target, key, value) {
            target[key] = value;
            watchers.get(key)?.(value);
            return true;
        },
    });
    state.init();
    return state;
}

test('chat sends to the captured widget endpoint from a form context', async t => {
    const originalFetch = globalThis.fetch;
    const originalDocument = globalThis.document;
    t.after(() => { globalThis.fetch = originalFetch; globalThis.document = originalDocument; });
    let sent;
    globalThis.document = { querySelector() { return { content: 'csrf-test' }; } };
    globalThis.fetch = async (url, options) => {
        sent = { url, options };
        return { ok: true, json: async () => ({ reply: 'Open Commitment Planning.' }) };
    };
    const chat = widget('endpoint-test');
    chat.message = 'Help with target assignment';
    await chat.send();
    assert.equal(sent.url, 'https://spms.test/assistant/chat');
    assert.equal(JSON.parse(sent.options.body).message, 'Help with target assignment');
    assert.equal(chat.messages.at(-1).content, 'Open Commitment Planning.');
    assert.equal(chat.message, '');
});

test('minimizing and reopening keeps the exact unsent draft', () => {
    const chat = widget('minimize-test');
    chat.toggle();
    chat.message = '  My unfinished question\nabout MOV  ';
    chat.toggle();
    chat.toggle();
    assert.equal(chat.message, '  My unfinished question\nabout MOV  ');
    chat.clear();
});

test('drafts survive widget replacement and stay isolated by signed-in user', () => {
    const first = widget('draft-owner');
    first.message = 'My unfinished target question';
    first.destroy();
    const replacement = widget('draft-owner');
    assert.equal(replacement.message, 'My unfinished target question');
    assert.equal(widget('different-user').message, '');
    replacement.clear();
    assert.equal(widget('draft-owner').message, '');
});

test('a failed request restores the draft for retry', async t => {
    const originalFetch = globalThis.fetch;
    const originalDocument = globalThis.document;
    t.after(() => { globalThis.fetch = originalFetch; globalThis.document = originalDocument; });
    globalThis.document = { querySelector() { return { content: 'csrf-test' }; } };
    globalThis.fetch = async () => ({ ok: false, status: 503, json: async () => ({ message: 'Try again shortly.' }) });
    const chat = widget('failed-request');
    chat.message = 'Help with my IPCR';
    await chat.send();
    assert.equal(chat.message, 'Help with my IPCR');
    assert.equal(chat.error, 'Try again shortly.');
    assert.deepEqual(chat.messages, []);
    chat.clear();
});
