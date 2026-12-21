import { test } from 'node:test';
import assert from 'node:assert/strict';
import { allocationWarning, assignmentReview, assignmentStatus } from '../../resources/js/assignment-review.js';

const defaults = {
    mode: 'individual', issues: {}, parents: { 3: 2 }, measure: 'count',
    quantity: '10', whole: '1', unit: 'sessions',
};
const check = (items, overrides = {}) => allocationWarning({
    ...defaults, ...overrides, rows: {
        [overrides.mode || defaults.mode]: items.map(([id, qty]) => ({ id, qty })),
    },
});

test('switching PCR level uses only active shares and checks duplicate appointments and offices', () => {
    const rows = {
        opcr: [{ id: '1', qty: 10 }], dpcr: [{ id: '2', qty: 4 }], upcr: [{ id: '3', qty: 6 }, { id: '3', qty: 4 }],
        ipcr: [{ id: '7', qty: 4 }, { id: '7_office_3_1', qty: 6 }],
    };
    const checkLevel = mode => allocationWarning({ ...defaults, rows, mode });
    assert.equal(checkLevel('opcr'), '');
    assert.match(checkLevel('dpcr'), /remaining 6/);
    assert.match(checkLevel('upcr'), /each office only once/);
    assert.match(checkLevel('ipcr'), /one appointment/);
});

test('shows the difference while editing and ignores an empty optional row', () => {
    assert.match(check([[1, 5], [2, 4], [3, 3]]), /Allocated 12 of 10 sessions. Reduce the allocations by 2/);
    assert.match(check([[1, 5], [2, 4]]), /Allocate the remaining 1/);
    assert.equal(check([[1, 6], [2, 4], ['', 4]]), '');
    assert.match(check([[1, .5], [2, 9.5]]), /whole numbers/);
    assert.equal(check([[1, .1], [2, .2]], { whole: '0', quantity: '.3' }), '');
});

test('rates keep their full standard for every recipient', () => {
    const rate = { measure: 'rate', quantity: 90 };
    assert.equal(check([[1, 90], [2, 90]], rate), '');
    assert.match(check([[1, 45], [2, 45]], rate), /full 90%/);
});

test('employee limits apply to counts by person, including secondary office appointments', () => {
    const options = { mode: 'ipcr', limits: { 1: 4, 3: 0 } };
    assert.match(check([['1_office_2_4', 5], [2, 5]], options), /capacity of 4 sessions/);
    assert.match(check([[3, 10]], options), /capacity of 0 sessions/);
    assert.equal(check([[1, 4], [2, 6]], options), '');
    assert.equal(check([[1, 10]], { ...options, measure: 'rate' }), '');
});

test('a person with two appointments and a division with its unit cannot be counted twice', () => {
    assert.match(check([['1', 5], ['1_office_3_2', 5]]), /one appointment/);
    assert.match(check([['2', 5], ['3', 5]], { mode: 'office' }), /division or its units/);
    assert.equal(check([['1', 5], ['3', 5]], { mode: 'office' }), '');
    assert.equal(check([[1, 10]], { issues: { 1: 'Check duties.' } }), 'Check duties.');
});

test('invalid submission stays editable and a corrected allocation submits once', () => {
    const form = assignmentReview('individual', { individual: [{ id: '1', qty: 12 }] }, {}, {});
    form.$root = { elements: { measurement: { value: 'count' }, quantity: { value: '10' },
        whole_numbers: { value: '1' }, unit: { value: 'sessions' } } };
    let blocked = 0;
    let focused = 0;
    form.$refs = { warning: { focus() { focused++; } } };
    const event = { preventDefault() { blocked++; } };
    form.submit(event);
    assert.equal(form.sending, false);
    assert.equal(focused, 1);
    form.rows.individual[0].qty = '10';
    form.submit(event);
    assert.equal(form.sending, true);
    assert.equal(form.warning, '');
    form.submit(event);
    assert.equal(blocked, 2);
});

test('background review shows a recommendation without resetting the next target', async t => {
    const findings = [{ title: 'Verify duties', recommendation: 'Check office responsibility.' }];
    const response = { ok: true, json: async () => ({ status: 'review', findings }) };
    const fetchStatus = t.mock.method(globalThis, 'fetch', async () => response);
    const review = assignmentStatus('/status');
    await review.refresh();
    assert.equal(review.tone, 'warning');
    assert.deepEqual(review.findings, findings);
    review.destroy();
    await review.refresh();
    assert.equal(fetchStatus.mock.callCount(), 1);
});

test('unavailable and outdated checks never claim a clean result', async t => {
    assert.match(assignmentStatus(null).message, /unavailable/);
    t.mock.method(globalThis, 'fetch', async () => ({ ok: true, json: async () => ({ status: 'outdated' }) }));
    const review = assignmentStatus('/status');
    await review.refresh();
    assert.match(review.message, /fresh check/);
    assert.equal(review.tone, 'warning');
});
