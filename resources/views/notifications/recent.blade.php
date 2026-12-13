<ul class="divide-y divide-gray-200">
    @forelse($notifications as $notification)
        @php
            $title = $notification->data['title'] ?? 'SPMS Notification';
            $summary = Str::limit($notification->data['message'] ?? 'You have a new SPMS notification.', 115);
        @endphp
        <li>
            @if($notification->read_at)
                <a href="{{ \App\Support\NotificationUrl::resolve($notification->data['url'] ?? null) }}" class="block w-full px-4 py-3 text-left hover:bg-gray-50">
                    @include('notifications.preview-item')
                </a>
            @else
                <form method="POST" action="{{ route('notifications.read', $notification) }}">
                    @csrf
                    @method('PATCH')
                    <button type="submit" class="block w-full bg-blue-50 px-4 py-3 text-left hover:bg-blue-100">
                        @include('notifications.preview-item')
                    </button>
                </form>
            @endif
        </li>
    @empty
        <li class="px-4 py-3 text-sm text-gray-500">No notifications yet.</li>
    @endforelse
</ul>
