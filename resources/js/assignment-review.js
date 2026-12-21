// Mirror server validation in hundredths so that e.g. 0.1 + 0.2 matches 0.3.
export function allocationWarning({ mode, rows, issues, parents, measure, quantity, whole, unit, limits = {} }) {
    const recipients = rows[mode].filter(row => row.id);
    if (!recipients.length) return 'Choose a recipient to assign this target.';
    const ids = recipients.map(row => String(row.id));
    if (mode === 'individual' || mode === 'ipcr') {
        if (new Set(ids.map(id => id.split('_office_')[0])).size !== ids.length) {
            return 'Choose only one appointment per person for this target.';
        }
        const issue = ids.find(id => issues[id]);
        if (issue) return issues[issue];
    } else if (new Set(ids).size !== ids.length) {
        return 'Choose each office only once.';
    } else if (ids.some(id => ids.includes(String(parents[id])))) {
        return 'Choose either the division or its units to avoid counting the same work twice.';
    }
    if (!(quantity > 0) || recipients.some(row => !(row.qty > 0))) {
        return 'Enter a positive target and allocation for each selected recipient.';
    }
    if (measure === 'rate') {
        if (quantity > 100) return 'A percentage standard cannot exceed 100%.';
        return recipients.some(row => Number(row.qty) !== Number(quantity))
            ? 'Each recipient needs the full ' + Number(quantity) + '% standard. Do not split a rate.' : '';
    }
    if (measure !== 'count') return 'Use Commitment Planning to review shared or narrative targets.';
    if (Number(whole) && recipients.some(row => !Number.isInteger(Number(row.qty)))) {
        return 'Use whole numbers for each recipient.';
    }
    for (const [index, row] of recipients.entries()) {
        const limit = limits[String(row.id).split('_office_')[0]];
        if (limit != null && Number(row.qty) > Number(limit)) {
            return 'Allocation ' + (index + 1) + ' exceeds the recorded capacity of ' + Number(limit) + ' ' + unit + '. Reduce the quantity or split the work.';
        }
    }
    const total = Math.round(quantity * 100);
    const allocated = recipients.reduce((sum, row) => sum + Math.round(row.qty * 100), 0);
    if (total === allocated) return '';
    const adjustment = allocated > total ? 'Reduce the allocations by ' : 'Allocate the remaining ';
    return 'Allocated ' + allocated / 100 + ' of ' + total / 100 + ' ' + unit + '. ' +
        adjustment + Math.abs(allocated - total) / 100 + ' before assigning.';
}

export function assignmentReview(mode, rows, issues, parents, limits = {}) {
    return {
        mode, rows, issues, parents, sending: false, warning: '',
        check() {
            const fields = this.$root.elements;
            this.warning = allocationWarning({
                mode: this.mode, rows: this.rows, issues: this.issues, parents: this.parents, limits,
                measure: fields.measurement.value, quantity: fields.quantity.value,
                whole: fields.whole_numbers.value, unit: fields.unit.value.trim(),
            });
        },
        submit(event) {
            this.check();
            if (this.sending || this.warning) {
                event.preventDefault();
                if (this.warning) this.$refs.warning.focus();
                return;
            }
            this.sending = true;
        },
    };
}

export function assignmentStatus(url) {
    const messages = {
        pending: 'AI is checking for possible conflicts. You can continue with the next target.',
        failed: 'The AI check was unavailable. Review the target manually or retry the check.',
        review: 'Possible conflict. Review the suggestion before making any corrections.',
        completed: 'No conflicts were flagged.',
        outdated: 'The records changed. Run a fresh check to review them.',
        unavailable: 'Updates are unavailable. Open the check to see its status.',
    };
    let timer;
    let stopped = false;
    let attempts = 0;
    return {
        tone: url ? 'info' : 'warning',
        message: url ? messages.pending : messages.failed,
        findings: [],
        init() { if (url) this.refresh(); },
        destroy() { stopped = true; clearTimeout(timer); },
        async refresh() {
            if (stopped) return;
            try {
                const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store',
                    headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(12000) });
                if (!response.ok || response.redirected) throw new Error();
                const { status, findings } = await response.json();
                if (stopped) return;
                this.message = messages[status] || messages.unavailable;
                this.tone = ['pending', 'completed'].includes(status) ? 'info' : 'warning';
                this.findings = status === 'review' ? findings : [];
                if (status !== 'pending') return;
            } catch {
                this.message = messages.unavailable;
                this.tone = 'warning';
            }
            if (!stopped && ++attempts < 60) timer = setTimeout(() => this.refresh(), attempts < 5 ? 3500 : 11000);
        },
    };
}
