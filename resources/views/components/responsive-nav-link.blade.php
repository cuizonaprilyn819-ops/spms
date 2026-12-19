@props(['active'])

@php
$section = basename(parse_url($attributes->get('href', ''), PHP_URL_PATH) ?? '');
$classes = ($active ?? false)
            ? 'spms-nav-link is-active block w-full rounded-xl px-3.5 py-3.5 text-start text-sm font-semibold text-white transition focus:outline-none focus:ring-2 focus:ring-spms-sky'
            : 'spms-nav-link block w-full rounded-xl px-3.5 py-3.5 text-start text-sm font-medium text-white/80 transition hover:bg-white/10 hover:text-white focus:outline-none focus:ring-2 focus:ring-spms-sky';
@endphp

<a @if($active ?? false) aria-current="page" @endif {{ $attributes->merge(['class' => $classes]) }}>
    <x-workspace-icon :section="$section" class="h-5 w-5" />
    <span class="min-w-0 flex-1">{{ $slot }}</span>
</a>
