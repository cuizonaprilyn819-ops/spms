import { test } from 'node:test';
import assert from 'node:assert/strict';
import ipcrReview from '../../resources/js/ipcr-review.js';

function review(t, fields) {
    const fetch = globalThis.fetch;
    t.after(() => { globalThis.fetch = fetch; });
    const root = {
        dataset: { url: '/planning/1/ipcr-wording', auto: '0' },
        elements: { _token: { value: 'csrf' }, signature: { value: 'draft' } },
        querySelectorAll: () => fields,
    };
    return Object.assign(ipcrReview(), {
        $root: root,
        $el: root,
        $dispatch(event, value) {
            assert.equal(event, 'ipcr-edited');
            this.unsaved = value;
        },
    });
}

test('suggestions require opt-in and preserve input typed while waiting', async t => {
    const fields = ['1', '2', '3'].map(action => ({ dataset: { action }, value: '', defaultValue: '' }));
    const state = review(t, fields);
    let calls = 0;
    globalThis.fetch = async (url, request) => {
        calls++;
        assert.equal(url, state.$root.dataset.url);
        assert.equal(request.headers['X-CSRF-TOKEN'], 'csrf');
        assert.deepEqual(JSON.parse(request.body), { signature: 'draft' });
        return { ok: true, json: async () => ({ actions: { 1: 'First', 2: 'Second', 3: 'Third' } }) };
    };
    state.init();
    assert.equal(calls, 0);
    const pending = state.suggest();
    fields[0].value = 'Typed';
    fields[1].dataset.edited = '1';
    await state.suggest();
    await pending;
    assert.equal(calls, 1);
    assert.deepEqual(fields.map(field => field.value), ['Typed', '', 'Third']);
    assert.equal(state.unsaved, true);
    assert.equal(state.busy, false);
});

test('AI failure leaves the saved draft editable', async t => {
    const state = review(t, []);
    globalThis.fetch = async () => ({ ok: false });
    await state.suggest();
    assert.match(state.message, /unavailable/);
    assert.equal(state.busy, false);
});
