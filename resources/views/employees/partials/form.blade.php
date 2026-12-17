<form
    method="POST"
    action="{{ $action }}"
    class="space-y-6"
    x-data="{ selectedRole: {{ Illuminate\Support\Js::from(old('role', isset($employee) ? $employee->roles->first()?->name : '')) }} }"
>
    @csrf
    @if ($method !== 'POST')
        @method($method)
    @endif

    <div class="grid gap-6 sm:grid-cols-2">
        <div>
            <x-input-label for="name" :value="__('Full Name')" />
            <x-text-input id="name" name="name" type="text" class="mt-1 block w-full" :value="old('name', $employee?->name)" required autofocus />
            <x-input-error :messages="$errors->get('name')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" name="email" type="email" class="mt-1 block w-full" :value="old('email', $employee?->email)" required />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>
    </div>

    <div class="grid gap-6 sm:grid-cols-2">
        <div>
            <x-input-label for="office_id" :value="__('Office')" />
            <x-searchable-select
                id="office_id"
                name="office_id"
                :options="$offices->map(fn ($office) => ['value' => $office->id, 'label' => $office->assignment_label.($office->is_active ? '' : ' (Inactive — current assignment)')])->values()->all()"
                :selected="old('office_id', $employee?->office_id)"
                placeholder="Search offices..."
            />
            <x-input-error :messages="$errors->get('office_id')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="role" :value="__('Role')" />
            <select id="role" name="role" x-model="selectedRole" class="mt-1 block w-full rounded-lg border-gray-300 shadow-sm focus:border-spms-sky focus:ring-spms-sky" required>
                <option value="">Select role</option>
                @foreach ($roles as $role)
                    <option value="{{ $role->name }}" @selected(old('role', isset($employee) ? $employee->roles->first()?->name : null) === $role->name)>
                        {{ match ($role->name) {
                            'Unit Head', 'Division Head' => $role->name.' / Supervisor',
                            'Supervisor' => 'Keep existing role',
                            default => $role->name,
                        } }}
                    </option>
                @endforeach
            </select>
            <x-input-error :messages="$errors->get('role')" class="mt-2" />
            @role('Administrator')
                <p class="mt-2 text-xs text-gray-500">Planning Officer, HR/HR Head, and Campus Director each allow one account across the entire system. Occupied roles are hidden when adding or assigning another user. To replace a holder, change their role first.</p>
            @endrole
        </div>
    </div>

    <fieldset class="grid gap-4 rounded-lg border border-gray-200 p-4 sm:grid-cols-2">
        <legend class="px-2 text-sm font-semibold">Second office appointment (optional)</legend>
        <div>
            <x-input-label for="secondary_office_id" value="Second office" />
            <select id="secondary_office_id" name="secondary_office_id" class="mt-1 w-full rounded-lg border-gray-300">
                <option value="">No second office</option>
                @foreach ($offices->where('is_active', true) as $office)
                    <option value="{{ $office->id }}" @selected((int) old('secondary_office_id', $employee?->secondaryOfficeAppointment?->office_id) === $office->id)>{{ $office->assignment_label }}</option>
                @endforeach
            </select>
            <x-input-error :messages="$errors->get('secondary_office_id')" />
        </div>
        <div>
            <x-input-label for="secondary_role" value="Role in second office" />
            <select id="secondary_role" name="secondary_role" class="mt-1 w-full rounded-lg border-gray-300">
                <option value="">Select role</option>
                @foreach (\App\Models\SecondaryOfficeAppointment::ROLES as $role)
                    <option value="{{ $role }}" @selected(old('secondary_role', $employee?->secondaryOfficeAppointment?->role?->name) === $role)>{{ $role }}</option>
                @endforeach
            </select>
            <x-input-error :messages="$errors->get('secondary_role')" />
        </div>
    </fieldset>

    <div>
        <x-input-label for="position_title" :value="__('Position Title')" />
        <x-text-input id="position_title" name="position_title" type="text" maxlength="255" class="mt-1 block w-full"
            :value="old('position_title', $employee?->positionTitle?->title)" />
        <x-input-error :messages="$errors->get('position_title')" class="mt-2" />
    </div>

    @unless ($employee)
    <div class="grid gap-6 sm:grid-cols-2">
        <div>
            <x-input-label for="password" :value="__('Initial Password')" />
            <x-text-input id="password" name="password" type="password" class="mt-1 block w-full" required autocomplete="new-password" />
            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="password_confirmation" :value="__('Confirm Password')" />
            <x-text-input id="password_confirmation" name="password_confirmation" type="password" class="mt-1 block w-full" required autocomplete="new-password" />
        </div>
    </div>
    @endunless

    <div class="flex items-center justify-end gap-3">
        <a href="{{ route('employees.index') }}" class="rounded-lg border border-gray-300 px-5 py-3 text-sm font-semibold text-spms-ink transition hover:bg-gray-50">Cancel</a>
        <x-primary-button>{{ $submit }}</x-primary-button>
    </div>
</form>
