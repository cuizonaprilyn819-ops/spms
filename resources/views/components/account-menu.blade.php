<div class="relative ml-auto flex items-center gap-2" x-data="{
    notificationsOpen: false, loadingNotifications: false, notificationsError: false, notificationsHtml: '',
    async toggleNotifications(url) {
        this.notificationsOpen = !this.notificationsOpen;
        if (!this.notificationsOpen || this.loadingNotifications) return;
        this.loadingNotifications = true;
        this.notificationsError = false;
        try {
            const response = await fetch(url, { headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' }, cache: 'no-store' });
            if (!response.ok || response.redirected) throw new Error();
            this.notificationsHtml = await response.text();
        } catch {
            this.notificationsError = true;
        } finally {
            this.loadingNotifications = false;
        }
    }
}" @click.outside="notificationsOpen = false"
    @keydown.escape="if (notificationsOpen) { $event.stopPropagation(); notificationsOpen = false; $refs.notificationsButton.focus(); }">
    <button x-ref="notificationsButton" type="button" data-url="{{ route('notifications.recent') }}"
        @click="toggleNotifications($el.dataset.url)" :aria-expanded="notificationsOpen" aria-controls="recent-notifications" class="relative inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-spms-ink hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-spms-sky" aria-label="Notifications{{ $unreadCount ? ', '.$unreadCount.' unread' : ', no unread notifications' }}" title="Notifications">
        <svg class="h-6 w-6" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4" />
        </svg>
        @if ($unreadCount)
            <span class="absolute right-0 top-0 rounded-full bg-spms-red px-1.5 text-xs font-bold text-white" aria-hidden="true">{{ $unreadCount > 99 ? '99+' : $unreadCount }}</span>
        @endif
    </button>
    <section id="recent-notifications" x-cloak x-show="notificationsOpen" x-transition
        class="absolute right-0 top-full z-50 mt-2 w-80 max-w-[calc(100vw-2rem)] overflow-hidden rounded-lg border border-gray-200 bg-white shadow-lg"
        aria-labelledby="recent-notifications-heading">
        <h2 id="recent-notifications-heading" class="border-b border-gray-200 px-4 py-3 text-sm font-semibold text-spms-ink">Notifications</h2>
        <div class="max-h-64 overflow-y-auto" :aria-busy="loadingNotifications">
            <p x-show="loadingNotifications" class="px-4 py-3 text-sm text-gray-600" role="status">Loading notifications…</p>
            <p x-show="!loadingNotifications && notificationsError" class="px-4 py-3 text-sm text-gray-600" role="status">Preview unavailable. Open all notifications to try again.</p>
            <div x-show="!loadingNotifications && !notificationsError" x-html="notificationsHtml"></div>
        </div>
        <a href="{{ route('notifications.index') }}" class="block border-t border-gray-200 px-4 py-3 text-center text-sm font-semibold text-spms-navy hover:bg-gray-50 focus-visible:underline">See all notifications</a>
    </section>
        <div class="relative" x-data="{ accountOpen: false }" @click.outside="accountOpen = false" @keydown.escape.prevent="accountOpen = false; $refs.accountButton.focus()">
            <button x-ref="accountButton" type="button" aria-label="Account menu for {{ Auth::user()->name }}" @click="notificationsOpen = false; accountOpen = !accountOpen" :aria-expanded="accountOpen" aria-controls="account-menu" class="flex items-center gap-3 rounded-lg px-3 py-2 text-right hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-spms-sky">
                <span class="spms-account-avatar relative" aria-hidden="true">{{ mb_substr(Auth::user()->name, 0, 1) }}
                    @if($officeMode === 'Secondary')
                        <span class="absolute -bottom-1 -right-1 rounded-full bg-spms-navy px-1 text-[10px] font-bold text-white">2</span>
                    @endif
                </span>
                <span class="min-w-0 max-w-[15rem]">
                    @if($officeMode)
                        <span class="block truncate text-sm font-semibold text-spms-ink">{{ Auth::user()->office?->name ?? 'Southern Leyte State University' }}</span>
                        <span class="block truncate text-xs text-spms-navy">{{ $officeMode }} office · {{ Auth::user()->roles->pluck('name')->join(', ') }}</span>
                    @else
                        <span class="block truncate text-sm font-semibold text-spms-ink">{{ Auth::user()->name }}</span>
                        <span class="block truncate text-xs text-gray-500">{{ Auth::user()->email }}</span>
                    @endif
                </span>
                <svg class="h-4 w-4 text-gray-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="m6 9 6 6 6-6"/></svg>
            </button>
            <div id="account-menu" x-cloak x-show="accountOpen" x-transition class="absolute right-0 z-50 mt-2 {{ $officeMode ? 'w-80' : 'w-48' }} max-w-[calc(100vw-3rem)] rounded-lg border border-gray-200 bg-white p-2 shadow-lg">
                @if ($officeMode)
                    <div class="break-words border-b border-gray-200 px-3 py-2 text-xs text-gray-600">
                        <p class="text-sm font-semibold text-spms-ink">{{ Auth::user()->name }}</p>
                        <p>{{ Auth::user()->email }}</p>
                        <p class="mt-3 font-semibold text-spms-navy">{{ $officeMode }} office · Active</p>
                        <p class="text-sm font-semibold text-spms-ink">{{ Auth::user()->office?->name ?? 'Southern Leyte State University' }}</p>
                        <p>{{ Auth::user()->roles->pluck('name')->join(', ') }}</p>
                        <form method="POST" action="{{ route('office-appointment.update') }}" class="my-2">
                            @csrf
                            <input type="hidden" name="secondary" value="{{ $officeMode === 'Secondary' ? '0' : '1' }}">
                            <button type="submit" class="w-full rounded-lg border border-blue-200 bg-blue-50 p-3 text-left text-spms-navy hover:bg-blue-100">
                                <span class="block font-semibold">Switch to {{ $officeMode === 'Secondary' ? 'primary' : 'secondary' }} office →</span>
                                <span class="block text-sm font-semibold">{{ $switchOffice ?? 'Southern Leyte State University' }}</span>
                                <span class="block">{{ $switchRole }}</span>
                            </button>
                        </form>
                    </div>
                @endif
                <a href="{{ route('profile.edit') }}" class="block rounded-lg px-3 py-2 text-sm text-spms-ink hover:bg-gray-50">Profile</a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="block w-full rounded-lg px-3 py-2 text-left text-sm text-spms-red hover:bg-gray-50">Log Out</button>
                </form>
            </div>
        </div>
</div>
