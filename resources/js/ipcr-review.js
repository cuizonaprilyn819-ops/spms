export default function ipcrReview() {
    return {
        busy: false,
        message: '',
        init() {
            if (this.$el.dataset.auto === '1') this.suggest();
        },
        checkEdits() {
            const edited = [...this.$root.querySelectorAll('[data-action]')].some(field => field.value !== field.defaultValue);
            this.$dispatch('ipcr-edited', edited);
            this.message = edited ? 'Save your reviewed actions before submitting, or reset the changes.' : '';
        },
        async suggest() {
            if (this.busy) return;
            const form = this.$root;
            this.busy = true;
            this.message = 'Preparing suggestions. You can keep editing.';
            try {
                const response = await fetch(form.dataset.url, {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': form.elements._token.value },
                    body: JSON.stringify({ signature: form.elements.signature.value }),
                });
                if (!response.ok) throw new Error();
                const { actions } = await response.json();
                let count = 0;
                for (const field of form.querySelectorAll('[data-action]')) {
                    const text = actions[field.dataset.action];
                    if (text && !field.value && !field.dataset.edited) {
                        field.value = text;
                        count++;
                    }
                }
                this.checkEdits();
                this.message = count ? 'Review and save the suggested actions before submitting.' : 'No new suggestions. You can enter actions yourself.';
            } catch {
                this.message = 'Suggestions unavailable. Your draft is saved and you can edit it manually.';
            } finally {
                this.busy = false;
            }
        },
    };
}
