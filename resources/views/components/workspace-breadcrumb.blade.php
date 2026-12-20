@php
    $section = explode('.', preg_replace('/^api\./', '', request()->route()?->getName() ?? 'dashboard'))[0];
    $pages = [
        'dashboard' => ['Workspace', 'Dashboard'], 'reports' => ['Performance work', 'My reports'],
        'opcrs' => ['Performance work', 'OPCR'], 'dpcrs' => ['Performance work', 'DPCR'],
        'upcrs' => ['Performance work', 'UPCR'], 'ipcrs' => ['Performance work', 'IPCR'],
        'planning' => ['Performance work', 'Commitment planning'],
        'my-targets' => ['Workspace', 'My assigned targets'],
        'target-documents' => ['Commitment Planning', 'Import targets from a document'], 'target-drafts' => ['Commitment Planning', 'Review target'],
        'office-targets' => ['Performance work', 'Office targets'], 'performance-targets' => ['Performance work', 'Performance targets'],
        'accomplishments' => ['Performance work', 'Accomplishments'], 'movs' => ['Performance work', 'Evidence / MOV'],
        'evaluations' => ['Review', 'Evaluations'], 'ratings' => ['Review', 'All ratings'],
        'historical-pcrs' => ['Archive', 'Historical PCRs'], 'report-workflow' => ['Performance work', 'Edit PCR'],
        'offices' => ['Organisation', 'Offices'], 'employees' => ['Organisation', 'Personnel'],
        'evaluation-cycles' => ['Organisation', 'Evaluation periods'], 'strategic-goals' => ['Organisation', 'Strategic goals'],
        'strategic-objectives' => ['Organisation', 'Strategic objectives'], 'notifications' => ['Workspace', 'Notifications'],
        'profile' => ['Account', 'My profile'], 'admin' => ['Account', 'Password administration'],
    ];
    [$group, $page] = request()->routeIs('planning.advanced-settings', 'api.planning.advanced-settings')
        ? ['Commitment Planning', 'Advanced Settings']
        : ($pages[$section] ?? ['Workspace', 'Performance management']);
@endphp
<nav class="spms-breadcrumb" aria-label="Breadcrumb">
    <a href="{{ route('dashboard') }}">Workspace</a>
    @if($group !== 'Workspace')
        <span aria-hidden="true">›</span>
        @if($group === 'Commitment Planning')
            <a href="{{ route('planning.index') }}">{{ $group }}</a>
        @else
            <span>{{ $group }}</span>
        @endif
    @endif
    <span aria-hidden="true">›</span><span aria-current="page">{{ $page }}</span>
</nav>
