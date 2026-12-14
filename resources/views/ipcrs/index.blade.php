<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="text-xl font-bold leading-tight text-spms-ink">{{ __('IPCR Management') }}</h2>
                <p class="mt-1 text-sm text-gray-500">Create, assign, view, and approve individual performance commitments.</p>
            </div>
            @if(Auth::user()->office_id)<a href="{{ route('ipcrs.create') }}" class="inline-flex items-center justify-center rounded-lg bg-spms-navy px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-spms-navy-hover focus:outline-none focus:ring-2 focus:ring-spms-sky focus:ring-offset-2">
                Prepare My IPCR
            </a>@endif
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <x-generate-ipcr />
            @if (session('status'))
                <div class="mb-5 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm font-medium text-green-700">
                    {{ session('status') }}
                </div>
            @endif

            <div class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm">
                <div class="overflow-x-auto">
                    <table data-workspace-table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-spms-surface">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-bold uppercase text-gray-500">IPCR</th>
                                <th class="px-6 py-3 text-left text-xs font-bold uppercase text-gray-500">Source</th>
                                <th class="px-6 py-3 text-left text-xs font-bold uppercase text-gray-500">Employee</th>
                                <th class="px-6 py-3 text-left text-xs font-bold uppercase text-gray-500">Status</th>
                                <th class="px-6 py-3 text-right text-xs font-bold uppercase text-gray-500">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 bg-white">
                            @forelse ($ipcrs as $ipcr)
                                <tr>
                                    <td class="px-6 py-4">
                                        <p class="font-semibold text-spms-ink">{{ $ipcr->title }}</p>
                                        <p class="mt-1 text-xs text-gray-500">Prepared by {{ $ipcr->preparedBy?->name }}</p>
                                    </td>
                                    <td class="px-6 py-4">
                                        <p class="text-sm font-semibold text-spms-ink">{{ $ipcr->upcr?->title ?? $ipcr->officeTarget?->title }}</p>
                                        <p class="mt-1 text-xs text-gray-500">{{ $ipcr->upcr?->dpcr?->title ?? 'Completed office target' }}</p>
                                    </td>
                                    <td class="px-6 py-4 text-sm text-gray-600">{{ $ipcr->employee->name }}</td>
                                    <td class="px-6 py-4">
                                        @if ($ipcr->isApproved())
                                            <span class="spms-badge inline-flex rounded-full bg-green-50 px-3 py-1 text-xs font-semibold text-green-700" data-tone="success">Approved</span>
                                        @else
                                            <span class="spms-badge inline-flex rounded-full bg-amber-50 px-3 py-1 text-xs font-semibold capitalize text-amber-700" data-tone="warning">{{ str_replace('_', ' ', $ipcr->status) }}</span>
                                        @endif
                                    </td>
                                    <td class="px-6 py-4 text-right">
                                        <a href="{{ route('ipcrs.show', $ipcr) }}" class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-semibold text-spms-ink transition hover:bg-gray-50">View</a>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="px-6 py-12 text-center text-sm text-gray-500">No IPCR records yet.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="mt-5">
                {{ $ipcrs->links() }}
            </div>
        </div>
    </div>
</x-app-layout>
