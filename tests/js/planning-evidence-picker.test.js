import { test } from 'node:test';
import assert from 'node:assert/strict';
import { planningEvidencePicker } from '../../resources/js/planning-evidence-picker.js';

globalThis.DataTransfer = class {
    files = [];
    items = { add: file => this.files.push(file) };
};
const image = (name, size = 1024) => ({ name, size, lastModified: 123 });
const picker = maxFiles => Object.assign(planningEvidencePicker({ maxFiles }), { $refs: { input: { files: [] } } });
const choose = (state, files) => state.choose({ target: { files } });

test('adding another selection and cancelling the picker keep previously selected files', () => {
    const state = picker(20);
    const first = image('session-1.png');
    const second = image('session-2.png');
    choose(state, [first]);
    choose(state, [second]);
    choose(state, []);
    choose(state, [first]);
    assert.deepEqual(state.$refs.input.files, [first, second]);
    state.remove(0);
    assert.deepEqual(state.$refs.input.files, [second]);
    state.remove(0);
    assert.deepEqual(state.$refs.input.files, []);
});

test('invalid additions and the remaining file limit preserve the valid selection', () => {
    const state = picker(2);
    const first = image('attendance.jpg');
    choose(state, [first]);
    for (const invalid of [[image('script.exe')], [image('large.png', 11 * 1024 * 1024)], [image('a.png'), image('b.png')]]) {
        choose(state, invalid);
        assert.ok(state.error);
        assert.deepEqual(state.$refs.input.files, [first]);
    }
});

test('combined file size is bounded without dropping the previous selection', () => {
    const state = picker(20);
    const first = image('one.png', 10 * 1024 * 1024);
    choose(state, [first]);
    choose(state, ['two.png', 'three.png', 'four.png'].map(name => image(name, 10 * 1024 * 1024)));
    assert.ok(state.error);
    assert.deepEqual(state.$refs.input.files, [first]);
});
