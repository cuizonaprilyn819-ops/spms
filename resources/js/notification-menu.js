// This component belongs to the active account menu. SPA navigation destroys it.
export function notificationMenu() {
    let timer, noticeTimer, pending;
    return {
        notificationsOpen: false,
        loadingNotifications: false,
        notificationsError: false,
        notificationsHtml: '',
        init() {
            timer = setInterval(() => this.loadNotifications(), 5000);
        },
        destroy() {
            clearInterval(timer);
            clearTimeout(noticeTimer);
            pending?.abort();
        },
        toggleNotifications() {
            this.notificationsOpen = !this.notificationsOpen;
            if (this.notificationsOpen) {
                this.$refs.newNotice.hidden = true;
                this.loadNotifications(true);
            }
        },
        async loadNotifications(opening = false) {
            if (document.hidden || (pending && !opening)) return;
            const button = this.$refs.notificationsButton;
            const main = document.querySelector('main[data-workspace]');
            if (!main || main.getAttribute('aria-busy') === 'true') return;
            pending?.abort();
            const controller = pending = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 10000);
            const preview = this.notificationsOpen;
            if (opening) this.loadingNotifications = true;
            try {
                const headers = { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' };
                if (!preview) headers['X-SPMS-Count-Only'] = '1';
                const response = await fetch(button.dataset.url, {
                    credentials: 'same-origin', cache: 'no-store', signal: controller.signal, headers,
                });
                if (!response.ok || response.redirected || response.headers.get('X-SPMS-Workspace') !== main.dataset.workspace) {
                    throw new Error('Notification preview unavailable');
                }
                const count = response.headers.get('X-SPMS-Unread');
                if (!/^\d+$/.test(count)) throw new Error('Unread count unavailable');
                const html = preview ? await response.text() : null;
                if (!button.isConnected || pending !== controller || document.hidden) return;
                const previous = Number(button.dataset.unreadCount);
                const unread = Number(count);
                if (unread !== previous) {
                    button.dataset.unreadCount = count;
                    button.setAttribute('aria-label', unread ? 'Notifications, ' + count + ' unread' : 'Notifications, no unread notifications');
                    for (const badge of document.querySelectorAll('[data-unread-badge]')) {
                        badge.textContent = unread > 99 ? '99+' : count;
                        badge.hidden = !unread;
                    }
                    const notice = this.$refs.newNotice;
                    clearTimeout(noticeTimer);
                    notice.hidden = unread <= previous || this.notificationsOpen;
                    if (!notice.hidden) noticeTimer = setTimeout(() => { notice.hidden = true; }, 6000);
                    document.dispatchEvent(new Event('spms:unread-changed'));
                }
                if (preview && this.notificationsOpen) {
                    this.notificationsHtml = html;
                    this.notificationsError = false;
                }
            } catch {
                if (pending === controller && preview) this.notificationsError = true;
            } finally {
                clearTimeout(timeout);
                if (pending === controller) {
                    this.loadingNotifications = false;
                    pending = null;
                }
            }
        },
    };
}
