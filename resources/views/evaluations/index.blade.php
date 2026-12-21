<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="text-xl font-bold leading-tight text-spms-ink">{{ __('Employee Evaluations') }}</h2>
                <p class="mt-1 text-sm text-gray-500">Review employee ratings, reviewer remarks and weighted scores for each evaluated target.</p>
            </div>
            <a href="{{ route('evaluations.create') }}" class="inline-flex items-center justify-center rounded-lg bg-spms-navy px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-spms-navy-hover focus:outline-none focus:ring-2 focus:ring-spms-sky focus:ring-offset-2">
                Rate Employee
            </a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            @if (session('status'))
                <div class="mb-5 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm font-medium text-green-700">
                    {{ session('status') }}
                </div>
            @endif

            <div class="mb-5 rounded-lg border border-gray-200 bg-white p-5 text-sm">
                <p><strong>Q</strong> = Quality · <strong>E</strong> = Efficiency · <strong>T</strong> = Timeliness · <strong>A</strong> = Average of Q, E and T.</p>
                <p class="mt-1">Weighted score = average × target weight. For example, a 4.00 average at 20% contributes 0.80.</p>
                <p class="mt-2">
                    @if(auth()->user()->showsPersonalTargets())
                        To submit your own evidence, open <a class="font-semibold underline" href="{{ route('my-targets.index') }}">My Assigned Targets</a>.
                    @endif
                    For targets assigned through <a class="font-semibold underline" href="{{ route('planning.index') }}">Commitment Planning</a>, the designated reviewer records ratings on the plan.
                </p>
            </div>
            <div class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm">
                <div class="overflow-x-auto">
                    <table data-workspace-table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-spms-surface">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-bold uppercase text-gray-500">Employee</th>
                                <th class="px-6 py-3 text-left text-xs font-bold uppercase text-gray-500">Target</th>
                                <th class="px-6 py-3 text-left text-xs font-bold uppercase text-gray-500">Remarks</th>
                                <th class="px-6 py-3 text-left text-xs font-bold uppercase text-gray-500">Q/E/T/A</th>
                                <th class="px-6 py-3 text-left text-xs font-bold uppercase text-gray-500">Adjectival</th>
                                <th class="px-6 py-3 text-left text-xs font-bold uppercase text-gray-500">Weighted</th>
                                <th class="px-6 py-3 text-left text-xs font-bold uppercase text-gray-500">Rated By</th>
                                <th class="px-6 py-3 text-right text-xs font-bold uppercase text-gray-500">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 bg-white">
                            @forelse ($evaluations as $evaluation)
                                <tr>
                                    <td class="px-6 py-4">
                                        <p class="font-semibold text-spms-ink">{{ $evaluation->employee?->name }}</p>
                                        <p class="mt-1 text-xs text-gray-500">{{ $evaluation->employee?->office?->name ?? 'No office assigned' }}</p>
                                    </td>
                                    <td class="px-6 py-4">
                                        <p class="font-semibold text-spms-ink">{{ $evaluation->target_title }}</p>
                                        <p class="mt-1 text-xs text-gray-500">Weight: {{ number_format((float) $evaluation->target_weight, 2) }}%</p>
                                    </td>
                                    <td class="px-6 py-4 text-sm leading-6 text-gray-600">{{ $evaluation->remarks ?: 'No remarks provided.' }}</td>
                                    <td class="px-6 py-4 text-sm font-semibold text-spms-ink">
                                        {{ number_format((float) ($evaluation->quality_rating ?? $evaluation->rating), 2) }} /
                                        {{ number_format((float) ($evaluation->efficiency_rating ?? $evaluation->rating), 2) }} /
                                        {{ number_format((float) ($evaluation->timeliness_rating ?? $evaluation->rating), 2) }} /
                                        {{ number_format((float) $evaluation->rating, 2) }}
                                    </td>
                                    <td class="px-6 py-4 text-sm font-semibold text-spms-navy">{{ $evaluation->adjectival_rating ?? 'Not rated' }}</td>
                                    <td class="px-6 py-4 text-sm font-semibold text-spms-green">{{ number_format((float) $evaluation->computed_rating, 2) }}</td>
                                    <td class="px-6 py-4 text-sm text-gray-600">{{ $evaluation->ratedBy?->name }}</td>
                                    <td class="px-6 py-4 text-right">
                                        <a href="{{ route('evaluations.show', $evaluation) }}" class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-semibold text-spms-ink transition hover:bg-gray-50">View</a>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="8" class="px-6 py-12 text-center text-sm text-gray-500">No ratings are visible here yet. Assigned targets appear here once a reviewer records an evaluation.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="mt-5">
                {{ $evaluations->links() }}
            </div>
        </div>
    </div>
</x-app-layout>
