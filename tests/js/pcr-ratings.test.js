import { test } from 'node:test';
import assert from 'node:assert/strict';
import { applyDraft } from '../../resources/js/pcr-ratings.js';

function ratingForm() {
    const fields = Object.fromEntries(['quality_rating', 'efficiency_rating', 'timeliness_rating', 'remarks']
        .map(name => [name, { dataset: {}, value: '' }]));
    const verification = [{ disabled: true }, { disabled: true }];
    const nodes = {
        '[data-rating-status]': {},
        '[data-rating-reason]': {},
        '[data-rating-check]': { hidden: true, querySelectorAll: () => verification },
    };
    const form = { elements: { namedItem: name => fields[name] }, querySelector: selector => nodes[selector] };
    return { fields, verification, nodes, form };
}

test('AI fills a draft with editable remarks and a required human check, without submitting', () => {
    const { form, fields, nodes, verification } = ratingForm();
    applyDraft(form, { q: 3.75, e: 4, t: 5, reason: 'Dated MOV confirms delivery.' });
    assert.deepEqual(Object.values(fields).map(field => field.value), [3.75, 4, 5, 'Dated MOV confirms delivery.']);
    assert.equal(nodes['[data-rating-check]'].hidden, false);
    assert.ok(verification.every(input => !input.disabled));
});

test('late drafts preserve edits, cleared fields and missing scores', () => {
    const { form, fields, nodes } = ratingForm();
    fields.quality_rating.value = '3';
    fields.efficiency_rating.dataset.edited = '1';
    fields.remarks.value = 'Reviewer notes';
    applyDraft(form, { q: 4, e: 5, t: null, reason: '<sample> No date' });
    assert.deepEqual(Object.values(fields).map(field => field.value), ['3', '', '', 'Reviewer notes']);
    assert.equal(nodes['[data-rating-status]'].textContent, 'Quality 4 · Efficiency 5 · Timeliness —');
    assert.equal(nodes['[data-rating-reason]'].textContent, '<sample> No date');
});
