<x-app-layout>
    <x-slot name="header">
        <h2 class="text-xl font-bold text-spms-ink">Office Targets</h2>
        <p class="mt-1 text-sm text-gray-600">Goals and progress for targets assigned to your campus.</p>
        <a href="{{ route('office-target-proposals.index') }}" class="mt-2 inline-block text-sm font-semibold text-spms-navy underline">Office target approvals</a>
        @if(auth()->user()->canProposeEmployeeTarget())
            <a href="{{ route('office-target-proposals.create', ['for_employee' => 1]) }}" class="spms-button spms-button-primary mt-2">Add employee target</a>
        @endif
    </x-slot>

    <div class="mx-auto max-w-7xl space-y-7 px-4 py-8 sm:px-6">
        @if($periods->isNotEmpty())
            <p class="text-sm text-gray-600">Progress is the average reported completion of targets with a recorded allocation.</p>
        @endif
        @forelse($periods as $period)
            <section class="space-y-3" aria-labelledby="campus-period-{{ $loop->index }}">
                <h3 id="campus-period-{{ $loop->index }}" class="font-semibold text-spms-ink">{{ $period['label'] }}</h3>
                @foreach($period['goals'] as $name => $goal)
                    <details class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm">
                        <summary class="cursor-pointer font-semibold text-spms-ink">
                            {{ $name }}
                            <span class="ml-2 text-sm font-normal text-spms-navy">{{ $goal['percent'] === null ? 'Progress unavailable' : $goal['percent'].'% progress' }}</span>
                        </summary>
                        @if($goal['percent'] !== null)
                            <progress class="mt-2 h-2 w-full accent-spms-navy" max="100" value="{{ $goal['percent'] }}" aria-label="Goal progress for {{ $name }}"></progress>
                        @endif
                        @foreach($goal['titles'] as $title => $objectives)
                            @if($title !== '')
                                <h4 class="mt-4 text-sm font-semibold text-spms-ink">{{ $title }}</h4>
                            @endif
                            @foreach($objectives as $objective => $group)
                                <details class="mt-3 rounded-lg border border-gray-200 px-4 py-3">
                                    <summary class="cursor-pointer text-sm font-semibold text-spms-navy">
                                        {{ $objective }}
                                        @if($group['percent'] !== null)
                                            <span class="ml-2 font-normal text-gray-600">{{ $group['percent'] }}%</span>
                                        @endif
                                    </summary>
                                    <ul class="mt-3 divide-y divide-gray-200">
                                        @foreach($group['targets'] as $target)
                                            <li class="flex flex-wrap items-center justify-between gap-3 py-3">
                                                <div class="min-w-0">
                                                    <p class="text-sm font-semibold text-spms-ink">{{ $target['title'] }}</p>
                                                    <p class="mt-1 text-xs text-gray-600">{{ implode(', ', $target['offices']) }}</p>
                                                    <p class="mt-1 text-xs text-gray-600">
                                                        @if($target['percent'] !== null)
                                                            {{ number_format($target['completed'], 2) }} / {{ number_format($target['required'], 2) }} {{ $target['unit'] }}
                                                            · {{ $target['percent'] }}%
                                                        @else
                                                            {{ $target['status'] }}
                                                        @endif
                                                        @if($target['deadline']) · Due {{ $target['deadline'] }} @endif
                                                    </p>
                                                </div>
                                                <a href="{{ route('office-targets.show', $target['id']) }}" class="spms-button spms-button-secondary" aria-label="View {{ $target['title'] }}">View target</a>
                                            </li>
                                        @endforeach
                                    </ul>
                                </details>
                            @endforeach
                        @endforeach
                    </details>
                @endforeach
            </section>
        @empty
            <p class="rounded-lg border border-gray-200 bg-white p-6 text-sm text-gray-600">No targets are assigned to offices in your campus yet.</p>
        @endforelse
    </div>
</x-app-layout>
