<x-app-layout>
    @if($officeMode && session('office_switched'))
        <p role="status" class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">
            Switched to your {{ strtolower($officeMode) }} office.
            <strong>{{ auth()->user()->office?->name ?? 'Southern Leyte State University' }}</strong>
            · {{ auth()->user()->roles->pluck('name')->join(', ') }}
        </p>
    @endif
    @if (isset($counts))
        @include('admin.dashboard')
    @else
        @php
            $user = Auth::user()->loadMissing(['office', 'roles']);
            $primaryRole = $user->roles->first()?->name ?? 'Team member';
            $roleDescriptions = [
                'Campus Director' => 'Review campus commitments and follow progress across your teams.',
                'Planning Officer' => 'Upload target planning documents from top management and prepare extracted target drafts.',
                'Supervisor' => 'Keep office targets, submissions, and employee progress in view.',
                'Division Head' => 'Keep division targets, submissions, and employee progress in view.',
                'Unit Head' => 'Keep unit targets, submissions, and employee progress in view.',
                'HR Head' => 'Monitor personnel progress and performance records.',
                'HR' => 'Review your targets and keep your performance records on track.',
                'HRM Office II' => 'Stay on top of your reports and assigned commitments.',
                'Employee' => 'Track your targets and the work you have submitted.',
            ];
            $now = now('Asia/Manila');
        @endphp

        <div class="spms-personal">
            <header class="ao-banner" data-action-plain>
                @include('admin.campus')
                <div class="ao-intro">
                    <p class="ao-kicker">@if($officeMode){{ $officeMode }} office · @endif{{ $primaryRole }} workspace</p>
                    @if($officeMode && $user->office)
                        <h1>Welcome to {{ $user->office->name }}</h1>
                    @else
                        <h1>Welcome, {{ $user->name }}.</h1>
                    @endif
                    <p>{{ $roleDescriptions[$primaryRole] ?? 'See your assignments and the work you submitted.' }}</p>
                </div>
                <nav aria-label="My shortcuts">
                    @hasanyrole('Campus Director|Planning Officer|Supervisor|Division Head|Unit Head')
                        <a href="{{ route('office-targets.index') }}">View office targets <span aria-hidden="true">→</span></a>
                    @endhasanyrole
                    @if($user->showsPersonalTargets())
                        <a href="{{ route('my-targets.index') }}">My targets &amp; MOV <span aria-hidden="true">→</span></a>
                    @endif
                    @hasanyrole('HR|HR Head|HRM Office II')
                        <a href="{{ route('reports.index') }}">Review reports <span aria-hidden="true">→</span></a>
                    @endhasanyrole
                </nav>
            </header>
            <x-target-deadlines />
            <x-remaining-targets compact />
            <div class="ao-heading">
                <h2>My progress</h2>
                <div class="ao-refresh">
                    <span data-dashboard-refresh role="status">
                        Updated <time datetime="{{ $now->toIso8601String() }}">{{ $now->format('g:i:s A') }} PHT</time>
                    </span>
                    <a data-action-plain href="{{ route('dashboard', request()->query(), absolute: false) }}" aria-label="Refresh dashboard">
                        <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M21 4v6h-6M3 20v-6h6M4 9a8.5 8.5 0 0 1 14-3l3 4M20 15a8.5 8.5 0 0 1-14 3l-3-4"/></svg>
                        Refresh
                    </a>
                </div>
            </div>
            @include('planning.dashboard')
            <div class="spms-progress-layout">
                <section class="ao-panel" aria-labelledby="target-status">
                    <h2 id="target-status" class="text-lg">Target Accomplishment Status</h2>
                    <p>Reported status of your current assignments and earlier standalone targets. Completed includes exceeded targets.</p>
                    <x-distribution-ring :values="$personalDashboard['progress']" caption="Targets" :colors="[1, 0, 4]" />
                </section>
                <div class="spms-summary-list">
                    @foreach([
                        ['Total Assigned Targets', 'assignedTargets', 'office-targets', 'people'],
                        ['Total Accomplishments', 'submittedAccomplishments', 'reports', 'document'],
                        ['Accomplished Targets', 'accomplishedTargets', 'evaluations', 'office'],
                    ] as [$label, $key, $icon, $color])
                        <div class="ao-card ao-{{ $color }}">
                            <x-workspace-icon :section="$icon" class="ao-icon" />
                            <span>{{ $label }}</span>
                            <strong>{{ number_format($personalDashboard[$key]) }}</strong>
                        </div>
                    @endforeach
                </div>
            </div>
            <x-workspace-shortcuts />
            @hasanyrole('HR|HR Head')
                <x-employee-ratings />
            @endhasanyrole
            @if($personalDashboard['employeeProgress']->isNotEmpty() || Auth::user()->hasAnyRole(['Campus Director', 'Supervisor', 'Division Head', 'Unit Head', 'HR Head']))
                <section class="mt-5 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="employee-progress-heading">
                    <div class="border-b border-slate-100 px-6 py-5">
                        <h2 id="employee-progress-heading" class="text-lg font-bold text-spms-ink">Employee Progress</h2>
                        <p class="mt-1 text-sm text-slate-500">{{ Auth::user()->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head']) ? 'Target and MOV progress for employees in your office.' : 'Employee progress in your campus and on targets you assigned to offices.' }}</p>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-slate-100">
                            <thead class="bg-spms-tint">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-bold uppercase text-gray-500">Employee</th>
                                    <th class="px-6 py-3 text-left text-xs font-bold uppercase text-gray-500">Office</th>
                                    <th class="px-6 py-3 text-center text-xs font-bold uppercase text-gray-500">Targets</th>
                                    <th class="px-6 py-3 text-center text-xs font-bold uppercase text-gray-500">Completed</th>
                                    <th class="px-6 py-3 text-left text-xs font-bold uppercase text-gray-500">Progress</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @forelse($personalDashboard['employeeProgress'] as $employeeProgress)
                                    <tr class="transition hover:bg-slate-50/70">
                                        <td class="px-6 py-4">
                                            <p class="text-sm font-semibold text-spms-ink">{{ $employeeProgress['name'] }}</p>
                                            <p class="mt-1 text-xs text-gray-500">{{ $employeeProgress['position'] }}</p>
                                        </td>
                                        <td class="px-6 py-4 text-sm text-gray-600">{{ $employeeProgress['office'] }}</td>
                                        <td class="px-6 py-4 text-center text-sm font-semibold text-spms-ink">{{ $employeeProgress['targets'] }}</td>
                                        <td class="px-6 py-4 text-center text-sm font-semibold text-spms-green">{{ $employeeProgress['completed'] }}</td>
                                        <td class="min-w-56 px-6 py-4">
                                            @if($employeeProgress['officeTargets'])
                                                <p class="text-sm font-semibold">MOV submitted: {{ $employeeProgress['submitted'] }} / {{ $employeeProgress['officeTargets'] }} targets</p>
                                                <div class="mt-2 h-2.5 overflow-hidden rounded-full bg-gray-200"><div class="h-full bg-spms-sky" style="width: {{ 100 * $employeeProgress['submitted'] / $employeeProgress['officeTargets'] }}%"></div></div>
                                                <p class="mt-1 text-xs text-gray-500">{{ $employeeProgress['submitted'] ? 'Evidence submitted for supervisor review.' : 'Awaiting employee submission.' }}</p>
                                            @endif
                                            @if($employeeProgress['ipcr']['count'])
                                                <p class="mt-2 text-xs text-gray-500">Current IPCR</p>
                                                @include('planning.progress-bars', ['values' => $employeeProgress['ipcr']])
                                            @endif
                                            @if($employeeProgress['reportTargets'])
                                            <p class="mt-2 text-xs text-gray-500">Standalone report targets</p>
                                            <div class="flex items-center gap-3">
                                                <div class="h-2.5 flex-1 overflow-hidden rounded-full bg-gray-200">
                                                    <div class="h-full rounded-full bg-spms-green" style="width: {{ min(100, $employeeProgress['average']) }}%"></div>
                                                </div>
                                                <span class="w-14 text-right text-sm font-bold text-spms-ink">{{ number_format($employeeProgress['average'], 1) }}%</span>
                                            </div>
                                            @elseif(! $employeeProgress['officeTargets'] && !$employeeProgress['ipcr']['count'])
                                                <span class="text-sm text-gray-500">No targets assigned</span>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="px-6 py-12 text-center text-sm text-gray-500">{{ Auth::user()->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head']) ? 'No Employee-role users are assigned to your office yet.' : 'No employees found in your campus or assigned targets.' }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif
        </div>
    @endif
    <div class="pb-6">
        <x-office-target-progress :rows="$officeProgress" />
        <x-target-activity-log :activity="$targetActivity" />
    </div>
</x-app-layout>
