import { test } from 'node:test';
import assert from 'node:assert/strict';
import { matchingParentPlans, planningParentSelection } from '../../resources/js/planning-parent-selection.js';

const period = { id: 1, multi_campus_enabled: true, uses_university_opcr: false };
const offices = [
    { id: 1, planning_level: 'office', organization_scope: 'campus', head_id: 1 },
    { id: 2, planning_level: 'division', organization_scope: 'campus', parent_office_id: 1, head_id: 2 },
    { id: 3, planning_level: 'unit', organization_scope: 'campus', parent_office_id: 2, head_id: 3 },
    { id: 4, planning_level: 'unit', organization_scope: 'campus', parent_office_id: 2, head_id: 4 },
    { id: 5, planning_level: 'unit', organization_scope: 'campus', parent_office_id: 2, head_id: 5 },
];
const plans = [
    { id: 1, level: 'opcr', office_id: 1, evaluation_cycle_id: 1, organization_scope: 'campus' },
    { id: 2, level: 'dpcr', office_id: 2, evaluation_cycle_id: 1, organization_scope: 'campus' },
    { id: 3, level: 'upcr', office_id: 3, evaluation_cycle_id: 1 },
    { id: 4, level: 'upcr', office_id: 4, evaluation_cycle_id: 1 },
    { id: 5, level: 'upcr', office_id: 5, evaluation_cycle_id: 1 },
    { id: 6, level: 'ipcr', office_id: 5, evaluation_cycle_id: 1, employee_id: 5 },
    { id: 7, level: 'upcr', office_id: 5, evaluation_cycle_id: 2 },
    { id: 8, level: 'opcr', office_id: 8, evaluation_cycle_id: 1, organization_scope: 'campus' },
];
const people = offices.map(office => ({ id: office.head_id, office_id: office.id, has_planning_duties: true }));
people.push({ id: 6, office_id: 3, has_planning_duties: true });
const ids = context => matchingParentPlans(plans, { period, ...context }).map(plan => plan.id);

test('organizational parents follow the immediate office hierarchy', () => {
    assert.deepEqual(ids({ office: offices[1], level: 'dpcr' }), [1]);
    assert.deepEqual(ids({ office: offices[4], level: 'upcr' }), [2]);
    assert.deepEqual(ids({ office: offices[4], level: 'dpcr' }), []);
    assert.deepEqual(ids({ office: offices[0], level: 'opcr' }), []);
});

test('personal IPCR parents use the employee office and the head actual level', () => {
    assert.deepEqual(ids({ office: offices[4], level: 'ipcr', employee: people[4] }), [5]);
    assert.deepEqual(ids({ office: offices[2], level: 'ipcr', employee: people[5] }), [3]);
    assert.deepEqual(ids({ office: offices[1], level: 'ipcr', employee: people[1] }), [2]);
    assert.deepEqual(ids({ office: offices[0], level: 'ipcr', employee: people[0] }), [1]);
    assert.deepEqual(ids({ office: offices[2], level: 'ipcr', employee: people[4] }), []);
    assert.deepEqual(ids({ office: offices[2], level: 'ipcr' }), []);
});

test('another period or a missing employee duty cannot supply a parent', () => {
    assert.deepEqual(ids({ period: { ...period, id: 2 }, office: offices[4], level: 'ipcr', employee: people[4] }), [7]);
    assert.deepEqual(ids({ office: offices[4], level: 'ipcr', employee: { ...people[4], has_planning_duties: false } }), []);
});

test('legacy and multi-campus office scopes follow their period configuration', () => {
    assert.deepEqual(ids({ period: { ...period, multi_campus_enabled: false }, office: offices[4], level: 'upcr' }), []);
    assert.deepEqual(ids({ office: { ...offices[4], organization_scope: 'legacy' }, level: 'upcr' }), []);
    assert.deepEqual(ids({ period: { ...period, multi_campus_enabled: false }, office: { ...offices[4], organization_scope: 'legacy' }, level: 'upcr' }), [2]);
});

test('university-based campus OPCRs only select their configured university root', () => {
    const universityPeriod = { ...period, uses_university_opcr: true, university_office_id: 20 };
    const campus = { ...offices[0], parent_office_id: 20 };
    const candidates = [
        ...plans,
        { id: 20, level: 'opcr', office_id: 20, evaluation_cycle_id: 1 },
        { id: 21, level: 'opcr', office_id: 20, evaluation_cycle_id: 2 },
        { id: 22, level: 'opcr', office_id: 20, evaluation_cycle_id: 1, parent_id: 20 },
    ];
    assert.deepEqual(matchingParentPlans(candidates, { period: universityPeriod, office: campus, level: 'opcr' }).map(plan => plan.id), [20]);
});

test('selection changes clear an invalid parent and select the only valid choice', () => {
    const form = { elements: {
        evaluation_cycle_id: { value: '1' }, office_id: { value: '5' }, level: { value: 'ipcr' },
        employee_id: { value: '5' }, parent_id: { value: '2' },
    } };
    const component = planningParentSelection({ plans, offices, periods: [period, { ...period, id: 3 }], people, current_user_id: 5 });
    component.$root = form;
    component.$nextTick = callback => callback();
    component.init();
    assert.equal(component.parentId, '5');
    assert.equal(component.headIpcr, true);
    form.elements.office_id.value = '3';
    component.changed({ target: { name: 'office_id' } });
    assert.equal(form.elements.employee_id.value, '');
    assert.equal(component.headIpcr, false);
    assert.equal(component.parentId, '');
    form.elements.employee_id.value = '6';
    component.changed({ target: { name: 'employee_id' } });
    assert.equal(component.parentId, '3');
    assert.equal(component.headIpcr, false);
    form.elements.evaluation_cycle_id.value = '3';
    component.changed({ target: { name: 'evaluation_cycle_id' } });
    assert.equal(component.parentId, '');
    assert.deepEqual(component.parents, []);
});

test('only the configured OPCR root can use a blank parent', () => {
    const form = { elements: {
        evaluation_cycle_id: { value: '1' }, office_id: { value: '1' }, level: { value: 'opcr' },
        employee_id: { value: '' }, parent_id: { value: '2' },
    } };
    const component = planningParentSelection({ plans, offices, periods: [period], people, current_user_id: 1 });
    component.$root = form;
    component.$nextTick = callback => callback();
    component.init();
    assert.equal(component.rootAllowed, true);
    assert.equal(component.parentId, '');
    form.elements.office_id.value = '5';
    component.changed({ target: { name: 'office_id' } });
    assert.equal(component.rootAllowed, false);
    assert.deepEqual(component.parents, []);
});
