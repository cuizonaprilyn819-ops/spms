<x-app-layout>
    <x-slot name="header">
        <h2 class="text-xl font-bold leading-tight text-spms-ink">{{ __('Edit Office') }}</h2>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-3xl px-4 sm:px-6 lg:px-8">
            <div class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm">
                @include('offices.partials.form', [
                    'office' => $office,
                    'action' => route('offices.update', $office),
                    'method' => 'PATCH',
                    'submit' => 'Update Office',
                ])
            </div>
            <section id="personnel-duties" class="mt-6 rounded-lg border border-gray-200 bg-white p-6 shadow-sm">
                <h3 class="text-lg font-semibold text-spms-ink">Personnel duties</h3>
                @if (session('status'))
                    <p role="status" class="mt-2 text-sm text-green-700">{{ session('status') }}</p>
                @endif
                @forelse ($personnel as $person)
                    <form method="POST" action="{{ route('planning.duties', $person) }}" class="mt-4 space-y-2 border-t border-gray-200 pt-4">
                        @csrf
                        <input type="hidden" name="duties_person" value="{{ $person->id }}">
                        <x-input-label for="planning-duties-{{ $person->id }}" :value="$person->name" />
                        <textarea id="planning-duties-{{ $person->id }}" name="planning_duties" rows="3" required maxlength="10000" class="block w-full rounded-lg border-gray-300">{{ (int) old('duties_person') === $person->id ? old('planning_duties') : $person->planning_duties }}</textarea>
                        @if ((int) old('duties_person') === $person->id)
                            <x-input-error :messages="$errors->get('planning_duties')" />
                        @endif
                        <x-primary-button>Save verified duties</x-primary-button>
                    </form>
                @empty
                    <p class="mt-2 text-sm text-slate-600">No personnel are assigned to this office.</p>
                @endforelse
            </section>
        </div>
    </div>
</x-app-layout>
