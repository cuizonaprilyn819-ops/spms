<x-app-layout>
    <x-slot name="header">
        <h2 class="text-xl font-bold leading-tight text-spms-ink">{{ \App\Models\Upcr::FORM_TITLE }}</h2>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-4xl px-4 sm:px-6 lg:px-8">
            <div class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm">
                <form method="POST" action="{{ route('upcrs.store') }}" class="space-y-6">
                    @csrf

                    <div>
                        <x-input-label :for="$parentField" :value="'Linked '.$parentLabel" />
                        <select id="{{ $parentField }}" name="{{ $parentField }}" class="mt-1 block w-full rounded-lg border-gray-300 shadow-sm focus:border-spms-sky focus:ring-spms-sky" required>
                            <option value="">Select {{ $parentLabel }}</option>
                            @foreach ($parentReports as $parent)
                                <option value="{{ $parent->id }}" @selected(old($parentField) == $parent->id)>
                                    {{ $parent->title }} · {{ ($parentLabel === 'OPCR' ? $parent : $parent->opcr)?->evaluationCycle?->label }}
                                </option>
                            @endforeach
                        </select>
                        @if($parentReports->isEmpty())
                            <p class="mt-2 text-sm text-amber-800">{{ $parentLabel === 'OPCR' ? 'An approved OPCR from your campus office is required.' : 'Your parent division has no DPCR available to link.' }}</p>
                        @endif
                        <x-input-error :messages="$errors->get($parentField)" class="mt-2" />
                    </div>

                    <div>
                        <p class="text-sm font-medium text-gray-700">Responsible Office Head</p>
                        @if($officeHead)
                            <p class="mt-1 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-sm text-spms-ink">{{ $officeHead->name }} · {{ $office->name }}</p>
                        @else
                            <p class="mt-1 text-sm text-amber-800">Configure your unit’s office head before creating a UPCR.</p>
                        @endif
                        <x-input-error :messages="$errors->get('office_head')" class="mt-2" />
                    </div>

                    <p class="text-sm text-gray-600">SPMS adds the unit’s assigned targets for this evaluation period and drafts an office-level summary. Review and edit the wording in the UPCR draft.</p>

                    <div class="flex items-center justify-end gap-3">
                        <a href="{{ route('upcrs.index') }}" class="rounded-lg border border-gray-300 px-5 py-3 text-sm font-semibold text-spms-ink transition hover:bg-gray-50">Cancel</a>
                        <x-primary-button :disabled="!$officeHead || $parentReports->isEmpty()">Create UPCR</x-primary-button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
