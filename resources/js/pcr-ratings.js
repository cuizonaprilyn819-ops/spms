const dimensions = { q: 'Quality', e: 'Efficiency', t: 'Timeliness' };

export function applyDraft(form, draft) {
    const fields = { remarks: draft.reason };
    const scores = Object.entries(dimensions).map(([key, label]) => {
        fields[label.toLowerCase() + '_rating'] = draft[key];
        return label + ' ' + (draft[key] ?? '—');
    });
    for (const [name, value] of Object.entries(fields)) {
        const field = form.elements.namedItem(name);
        if (value != null && !field.dataset.edited && field.value === '') field.value = value;
    }
    form.querySelector('[data-rating-status]').textContent = scores.join(' · ');
    form.querySelector('[data-rating-reason]').textContent = draft.reason;
    const check = form.querySelector('[data-rating-check]');
    check.hidden = false;
    check.querySelectorAll('input').forEach(input => { input.disabled = false; });
}

// One request for all pending targets, including after in-app navigation.
export function pcrRatings() {
    let timer, controller;
    let attempts = 0;
    return {
        init() {
            this.schedule();
        },
        destroy() {
            clearTimeout(timer);
            controller?.abort();
        },
        schedule() {
            if (!this.$root.querySelector('[data-rating-target][data-state="pending"]')) return;
            timer = setTimeout(() => document.hidden ? this.schedule() : this.checkRatings(), 4000);
        },
        async checkRatings(retryForm = null) {
            if (controller) return;
            clearTimeout(timer);
            const root = this.$root;
            const forms = [...root.querySelectorAll('[data-rating-target][data-state="pending"]')];
            const payload = { revision: root.dataset.revision, workspace: root.closest('main').dataset.workspace };
            if (retryForm) {
                if (retryForm.dataset.state === 'failed') payload.retry_id = retryForm.dataset.ratingTarget;
                attempts = 0;
                forms.push(retryForm);
                retryForm.querySelector('[data-rating-action]').hidden = true;
            }
            controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 12000);
            let drafts;
            try {
                const response = await fetch(root.dataset.ratingsUrl, {
                    method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
                    headers: {
                        Accept: 'application/json', 'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    },
                    body: JSON.stringify(payload),
                });
                if (response.ok && !response.redirected) drafts = (await response.json()).drafts;
            } catch {
                // Keep the reviewer's work intact during a connection failure.
            } finally {
                clearTimeout(timeout);
                controller = null;
            }
            if (!root.isConnected) return;
            attempts++;
            for (const form of forms) {
                const draft = drafts?.[form.dataset.ratingTarget];
                const status = form.querySelector('[data-rating-status]');
                const action = form.querySelector('[data-rating-action]');
                form.dataset.state = draft?.status ?? 'unavailable';
                if (draft?.status === 'ready') {
                    applyDraft(form, draft);
                } else if (draft?.status === 'pending' && attempts < 30) {
                    status.textContent = 'AI is preparing your draft. Your edits will be kept.';
                } else if (draft?.status === 'failed') {
                    status.textContent = 'AI could not prepare a draft. Retry or enter the ratings yourself.';
                    action.hidden = false;
                    action.querySelector('button').textContent = 'Retry AI ratings';
                } else if (!drafts || draft?.status === 'pending') {
                    form.dataset.state = 'paused';
                    status.textContent = 'The draft is taking longer than expected. Check again without leaving this page.';
                    action.hidden = false;
                    action.querySelector('button').textContent = 'Check again';
                } else {
                    status.textContent = 'The review has changed. Reload the plan before saving.';
                }
            }
            this.schedule();
        },
    };
}
