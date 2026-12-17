<form method="POST" action="{{ $action }}" class="space-y-6">
    @csrf
    @if ($method !== 'POST')
        @method($method)
    @endif

    <div>
        <x-input-label for="name" :value="__('Office Name')" />
        <x-text-input id="name" name="name" type="text" class="mt-1 block w-full" :value="old('name', $office?->name)" required autofocus />
        <x-input-error :messages="$errors->get('name')" class="mt-2" />
    </div>

    <div>
        <x-input-label for="code" :value="__('Office Code')" />
        <x-text-input id="code" name="code" type="text" class="mt-1 block w-full" :value="old('code', $office?->code)" />
        <x-input-error :messages="$errors->get('code')" class="mt-2" />
    </div>

    <div>
        <x-input-label for="description" :value="__('Description')" />
        <textarea id="description" name="description" rows="4" class="mt-1 block w-full rounded-lg border-gray-300 shadow-sm focus:border-spms-sky focus:ring-spms-sky">{{ old('description', $office?->description) }}</textarea>
        <x-input-error :messages="$errors->get('description')" class="mt-2" />
    </div>

    @if ($office)
        <div>
            <x-input-label for="head_id" value="Responsible head" />
            <select id="head_id" name="head_id" class="mt-1 block w-full rounded-lg border-gray-300">
                <option value="">Select an office head</option>
                @foreach ($office->employees()->role(['Campus Director', 'Division Head', 'Unit Head', 'Supervisor', 'HR Head'])->orderBy('name')->get() as $head)
                    <option value="{{ $head->id }}" @selected((int) old('head_id', $office->head_id) === $head->id)>{{ $head->name }}</option>
                @endforeach
            </select>
            <x-input-error :messages="$errors->get('head_id')" class="mt-2" />
        </div>
    @endif

    <div><x-input-label for="parent_office_id" value="Parent office (approving supervisor)" />
        <select id="parent_office_id" name="parent_office_id" class="mt-1 block w-full rounded-lg border-gray-300"><option value="">No parent office</option>
        @foreach(\App\Models\Office::where('is_active', true)->where('campus', $office?->campus ?? config('hinunangan.campus_id'))->whereKeyNot($office?->id ?? 0)->orderBy('name')->get() as $parent)
            <option value="{{ $parent->id }}" @selected((int) old('parent_office_id', $office?->parent_office_id) === $parent->id)>{{ $parent->name }}</option>
        @endforeach</select><x-input-error :messages="$errors->get('parent_office_id')" class="mt-2" />
    </div>

    <div>
        <p class="text-sm font-medium">Commitment reviewer</p>
        <p class="text-sm text-slate-600">{{ $office?->parentOffice?->head?->name ?? 'Assigned automatically from the parent office’s responsible head.' }}</p>
    </div>

    <div class="flex items-center justify-end gap-3">
        <a href="{{ route('offices.index') }}" class="rounded-lg border border-gray-300 px-5 py-3 text-sm font-semibold text-spms-ink transition hover:bg-gray-50">Cancel</a>
        <x-primary-button>{{ $submit }}</x-primary-button>
    </div>
</form>
