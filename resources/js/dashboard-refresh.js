export function installDashboardRefresh(Alpine) {
    let busy = false;
    async function refresh() {
        const marker = document.querySelector('[data-dashboard-refresh]');
        const main = marker?.closest('main');
        // A focused link can stay focused indefinitely after a click.
        const tracking = marker?.hasAttribute('data-tracking-refresh');
        const interacting = () => main.getAttribute('aria-busy') === 'true' ||
            (!tracking && (main.querySelector('form :focus, dialog[open]') ||
                [...main.querySelectorAll('select[name="rating_period"]')].some(select => !select.selectedOptions[0]?.defaultSelected)));
        if (!main || busy || document.hidden || interacting()) return;
        const url = location.href;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 12000);
        busy = true;
        try {
            const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', signal: controller.signal, headers: { Accept: 'text/html' } });
            if (!response.ok || response.redirected) throw new Error('Refresh unavailable');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const fresh = page.querySelector('[data-dashboard-refresh]')?.closest('main');
            if (!fresh) throw new Error('Please sign in again');
            if (location.href !== url || !marker.isConnected || document.hidden || interacting()) return;
            // Switching offices in another tab also changes the menu, permissions and CSRF token.
            if (main.dataset?.workspace !== fresh.dataset?.workspace) {
                location.reload();
                return;
            }
            if (tracking) {
                // Keep the actual filter controls, including focus and unfinished search terms.
                const open = new Set([...main.querySelectorAll('[data-tracking-key][open]')].map(d => d.dataset.trackingKey));
                for (const detail of fresh.querySelectorAll('[data-tracking-key]')) detail.open = open.has(detail.dataset.trackingKey);
                for (const selector of ['.tracking-overview', '#assignments']) {
                    const current = main.querySelector(selector);
                    const next = fresh.querySelector(selector);
                    if (current && next) current.replaceWith(next);
                }
            } else {
                if (main.querySelector('.target-deadlines details[open]')) {
                    const details = fresh.querySelector('.target-deadlines details');
                    if (details) details.open = true;
                }
                Alpine.mutateDom(() => {
                    Alpine.destroyTree(main);
                    main.replaceChildren(...fresh.childNodes);
                    Alpine.initTree(main);
                });
            }
        } catch {
            if (marker.isConnected && location.href === url) marker.textContent = 'Live update unavailable. Showing the last loaded data. Retrying automatically.';
        } finally {
            clearTimeout(timeout);
            busy = false;
        }
    }
    setInterval(refresh, 15000);
    document.addEventListener('visibilitychange', refresh);
    document.addEventListener('spms:unread-changed', refresh);
    window.addEventListener('online', refresh);
}
