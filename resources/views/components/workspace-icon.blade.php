@props(['section'])
@php
$icon = match ($section) {
    'employees', 'profile', 'admin' => 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M22 21v-2a4 4 0 0 0-3-3.87M15 3.13a4 4 0 0 1 0 7.75M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0',
    'notifications' => 'M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4',
    'offices' => 'M3 21h18M5 21V3h14v18M9 7h1M14 7h1M9 11h1M14 11h1M10 21v-5h4v5',
    'evaluation-cycles' => 'M8 2v4M16 2v4M3 10h18M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2M8 14h2M14 14h2',
    'my-targets', 'office-targets', 'office-target-proposals', 'target-conflicts', 'performance-targets' => 'M22 12a10 10 0 1 1-10-10M18 12a6 6 0 1 1-6-6M12 12 22 2M16 2h6v6',
    'accomplishments', 'evaluations', 'ratings' => 'M9 12l2 2 4-4M9 3H5v18h14V3h-4M9 2h6v4H9z',
    'movs' => 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M8 13h8M8 17h5',
    'reports', 'opcrs', 'dpcrs', 'upcrs', 'ipcrs', 'report-workflow', 'target-documents' => 'M4 3h16v18H4zM8 7h8M8 11h8M8 15h5',
    'planning', 'target-drafts' => 'M12 3v6M5 15v-3h14v3M3 15h4v6H3zM10 3h4M10 15h4v6h-4zM17 15h4v6h-4zM12 12v3',
    'historical-pcrs' => 'M3 3h18v5H3zM5 8v13h14V8M9 12h6',
    'strategic-goals', 'strategic-objectives' => 'M4 22V3M4 3h14l-3 5 3 5H4',
    default => 'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z',
};
@endphp
<svg {{ $attributes->class('shrink-0') }} viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $icon }}"/></svg>
