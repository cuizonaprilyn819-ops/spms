<span class="block break-words text-sm font-semibold text-spms-ink">{{ $title }}</span>
<span class="mt-1 block break-words text-xs text-gray-600">{{ $summary }}</span>
<span class="mt-1 block text-xs text-gray-500">{{ $notification->created_at->diffForHumans() }}@if(!$notification->read_at) · Unread @endif</span>
