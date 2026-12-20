const sameId = (left, right) => String(left ?? '') === String(right ?? '');

export function matchingParentPlans(plans, { period, office, level, employee }) {
    if (!period || !office) return [];
    if ((!period.multi_campus_enabled && office.organization_scope !== 'legacy')
        || (period.multi_campus_enabled && office.organization_scope === 'legacy')) return [];
    const candidates = plans.filter(plan => sameId(plan.evaluation_cycle_id, period.id) && !plan.employee_id);
    if (level === 'opcr') {
        if (!period.uses_university_opcr || office.planning_level !== 'office' || office.organization_scope !== 'campus'
            || !sameId(office.parent_office_id, period.university_office_id)) return [];
        return candidates.filter(plan => plan.level === 'opcr' && !plan.parent_id && sameId(plan.office_id, period.university_office_id));
    }
    if (level === 'ipcr') {
        if (!employee || !sameId(employee.office_id, office.id) || !employee.has_planning_duties) return [];
        const parentLevel = sameId(office.head_id, employee.id)
            ? { office: 'opcr', division: 'dpcr', unit: 'upcr' }[office.planning_level]
            : 'upcr';
        return candidates.filter(plan => plan.level === parentLevel && sameId(plan.office_id, office.id));
    }
    const hierarchy = { dpcr: ['division', 'opcr'], upcr: ['unit', 'dpcr'] }[level];
    if (!hierarchy || office.planning_level !== hierarchy[0] || !office.parent_office_id
        || (period.multi_campus_enabled && office.organization_scope !== 'campus')) return [];
    return candidates.filter(plan => plan.level === hierarchy[1] && sameId(plan.office_id, office.parent_office_id)
        && (!period.multi_campus_enabled || level !== 'dpcr' || plan.organization_scope === 'campus'));
}

export function planningParentSelection(data) {
    return {
        parents: [],
        parentId: '',
        rootAllowed: false,
        level: '',
        needsEmployee: false,
        headIpcr: false,
        init() { this.refresh(); },
        changed(event) {
            if (['evaluation_cycle_id', 'office_id', 'level', 'employee_id'].includes(event.target.name)) this.refresh(event);
        },
        refresh(event) {
            const form = this.$root;
            this.level = form.elements.level.value;
            const period = data.periods.find(item => sameId(item.id, form.elements.evaluation_cycle_id.value));
            const office = data.offices.find(item => sameId(item.id, form.elements.office_id.value));
            const employeeField = form.elements.employee_id;
            let employee = data.people.find(item => sameId(item.id, employeeField.value));
            if (this.level !== 'ipcr' || (employee && !sameId(employee.office_id, office?.id))) {
                employeeField.value = '';
                employee = undefined;
            }
            if (this.level === 'ipcr' && !employee && ['level', 'office_id'].includes(event?.target.name)) {
                const self = data.people.find(item => sameId(item.id, data.current_user_id) && sameId(item.office_id, office?.id));
                if (self) { employeeField.value = String(self.id); employee = self; }
            }
            this.needsEmployee = this.level === 'ipcr' && !employee;
            this.headIpcr = this.level === 'ipcr' && !!employee && sameId(office?.head_id, employee.id);
            this.rootAllowed = this.level === 'opcr' && office?.planning_level === 'office' && Boolean(period)
                && (period.uses_university_opcr
                    ? office.organization_scope === 'university' && sameId(office.id, period.university_office_id)
                    : office.organization_scope === (period.multi_campus_enabled ? 'campus' : 'legacy'));
            this.parents = matchingParentPlans(data.plans, { period, office, level: this.level, employee });
            const previous = this.parentId || form.elements.parent_id.value;
            this.parentId = this.parents.some(plan => sameId(plan.id, previous)) ? String(previous)
                : this.parents.length === 1 ? String(this.parents[0].id) : '';
            this.$nextTick(() => { form.elements.parent_id.value = this.parentId; });
        },
    };
}
