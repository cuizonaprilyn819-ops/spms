<?php

namespace App\Http\Controllers;

use App\Models\Office;
use App\Models\PositionTitle;
use App\Models\SecondaryOfficeAppointment;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;

class EmployeeController extends Controller
{
    private const ASSIGNABLE_ROLES = ['Division Head', 'Unit Head', 'Employee'];
    private const SINGLETON_ROLES = ['Planning Officer', 'HR', 'HR Head', 'Campus Director'];

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:200'],
            'office_id' => ['nullable', 'integer', 'exists:offices,id'],
        ]);
        $employees = User::with(['office', 'positionTitle', 'roles'])
            ->when($filters['search'] ?? null, function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->whereLike('name', '%'.$search.'%')
                        ->orWhereLike('email', '%'.$search.'%');
                });
            })
            ->when($filters['office_id'] ?? null, fn ($query, $office) => $query->where('office_id', $office))
            ->latest()
            ->paginate(10)
            ->withQueryString();
        $offices = app(\App\Services\ReferenceData::class)->officeOptions();

        return view('employees.index', compact('employees', 'offices'));
    }

    public function create(): View
    {
        return view('employees.create', $this->formData());
    }

    public function store(Request $request): RedirectResponse
    {
        DB::transaction(function () use ($request) {
            $this->lockRoleAssignments();
            $data = $this->validatedData($request);
            $appointment = $this->takeSecondaryAppointment($data);
            $data = $this->resolvePosition($data);
            $role = $data['role'];
            unset($data['role']);
            $employee = User::create($data);
            $employee->syncRoles([$role]);
            if ($appointment) {
                $employee->secondaryOfficeAppointment()->create($appointment);
            }
        });

        return redirect()
            ->route('employees.index')
            ->with('status', 'Employee added successfully.');
    }

    public function edit(User $employee): View
    {
        return view('employees.edit', [
            ...$this->formData($employee),
            'employee' => $employee->load(['office', 'positionTitle', 'roles', 'secondaryOfficeAppointment.role']),
        ]);
    }

    public function update(Request $request, User $employee): RedirectResponse
    {
        abort_if($request->filled('password') || $request->filled('password_confirmation'), 403);

        DB::transaction(function () use ($request, $employee) {
            $this->lockRoleAssignments();
            $employee = User::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $data = $this->validatedData($request, $employee);
            $changesAppointment = array_key_exists('secondary_office_id', $data);
            $appointment = $this->takeSecondaryAppointment($data);
            abort_if(! $changesAppointment && isset($data['office_id'])
                && (int) $employee->secondaryOfficeAppointment?->office_id === (int) $data['office_id'], 422, 'Choose different offices for the two appointments.');
            $data = $this->resolvePosition($data, $employee);
            $role = $data['role'];
            unset($data['role']);
            $employee->update($data);
            $employee->syncRoles([$role]);
            if ($changesAppointment && $appointment) {
                $employee->secondaryOfficeAppointment()->updateOrCreate([], $appointment);
            } elseif ($changesAppointment) {
                $employee->secondaryOfficeAppointment()->delete();
            }
        });

        return redirect()
            ->route('employees.index')
            ->with('status', 'Employee updated successfully.');
    }

    public function destroy(User $employee): RedirectResponse
    {
        if ($employee->hasRole('Administrator')) {
            return redirect()
                ->route('employees.index')
                ->with('status', 'Administrator accounts cannot be deleted.');
        }

        if ($employee->is(auth()->user())) {
            return redirect()
                ->route('employees.index')
                ->with('status', 'You cannot delete your own account while logged in.');
        }

        if ($employee->hasRetainedArchiveRecords()) {
            return redirect()->route('employees.index')->with('status', 'This account is linked to retained PCR history or a sign-in identity and cannot be deleted.');
        }

        $employee->delete();

        return redirect()
            ->route('employees.index')
            ->with('status', 'Employee deleted successfully.');
    }

    /**
     * @return array{offices: Collection<int, Office>, roles: Collection<int, Role>}
     */
    private function formData(?User $employee = null): array
    {
        $assignableRoles = $this->assignableRoles($employee);

        return [
            'offices' => app(\App\Services\ReferenceData::class)->officeOptions($employee),
            'roles' => Role::query()
                ->whereIn('name', $assignableRoles)
                ->orderByRaw("CASE name WHEN 'Campus Director' THEN 0 WHEN 'HR Head' THEN 1 WHEN 'Planning Officer' THEN 2 WHEN 'Division Head' THEN 3 WHEN 'Unit Head' THEN 4 WHEN 'Supervisor' THEN 5 ELSE 6 END")
                ->get(),
        ];
    }

    /**
     * @return array{name: string, email: string, office_id?: int|null, position_title?: string|null, position_title_id?: int|null, role: string, password?: string|null}
     */
    private function validatedData(Request $request, ?User $employee = null): array
    {
        $officeIds = Office::forCampus()->pluck('id')->all();
        if ($employee?->office_id) {
            $officeIds[] = $employee->office_id;
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($employee),
            ],
            'office_id' => ['nullable', 'integer', Rule::exists('offices', 'id')->whereIn('id', $officeIds)],
            'secondary_office_id' => ['required_with:secondary_role', 'nullable', 'integer', 'different:office_id', Rule::exists('offices', 'id')->whereIn('id', $officeIds)->where('is_active', true)],
            'secondary_role' => ['required_with:secondary_office_id', 'nullable', Rule::in(SecondaryOfficeAppointment::ROLES)],
            'position_title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'position_title_id' => [
                'nullable',
                'integer',
                Rule::exists('position_titles', 'id')->where('is_active', true),
            ],
            'role' => ['required', 'string', Rule::in($this->assignableRoles($employee))],
            ...($employee ? [] : ['password' => ['required', 'confirmed', Password::defaults()]]),
        ]);
    }

    /**
     * @return list<string>
     */
    private function assignableRoles(?User $employee = null): array
    {
        $roles = self::ASSIGNABLE_ROLES;
        if ($employee?->hasRole('Supervisor')) {
            $roles[] = 'Supervisor';
        }
        if (auth()->user()?->hasRole('Administrator')) {
            foreach (['Campus Director', 'HR Head', 'Planning Officer'] as $role) {
                // HR is the legacy equivalent of the HR Head selection; both use one seat.
                $equivalentRoles = $role === 'HR Head' ? ['HR', 'HR Head'] : [$role];
                $occupied = User::role($equivalentRoles)
                    ->when($employee, fn ($query) => $query->whereKeyNot($employee->id))->exists();
                if (! $occupied || $employee?->hasRole($role)) $roles[] = $role;
            }
            // Keep legacy HR holders editable without silently changing their permissions.
            if ($employee?->hasRole('HR')) $roles[] = 'HR';
        }

        return $roles;
    }

    private function lockRoleAssignments(): void
    {
        // The same locks protect empty seats and simultaneous create/update requests.
        Role::where('guard_name', 'web')->whereIn('name', self::SINGLETON_ROLES)
            ->orderBy('id')->lockForUpdate()->get();
    }

    private function takeSecondaryAppointment(array &$data): ?array
    {
        $officeId = $data['secondary_office_id'] ?? null;
        $role = $data['secondary_role'] ?? null;
        unset($data['secondary_office_id'], $data['secondary_role']);
        if (! $officeId) {
            return null;
        }
        if (! isset($data['office_id'])) {
            throw ValidationException::withMessages(['office_id' => 'Choose a primary office before adding a second appointment.']);
        }

        return ['office_id' => $officeId, 'role_id' => Role::findByName($role, 'web')->id];
    }

    private function resolvePosition(array $data, ?User $employee = null): array
    {
        $typed = array_key_exists('position_title', $data);
        $position = $typed ? $employee?->positionTitle : (isset($data['position_title_id']) ? PositionTitle::find($data['position_title_id']) : null);
        $title = $typed ? trim($data['position_title'] ?? '') : ($position?->title ?? '');
        if (in_array(mb_strtolower($title), ['office head', 'department head'], true) && ! in_array($data['role'], ['Supervisor', 'Division Head', 'Unit Head'], true)) {
            throw ValidationException::withMessages(['role' => 'Office Heads and Department Heads must have a Supervisor, Division Head, or Unit Head role.']);
        }
        if ($typed) {
            unset($data['position_title']);
            if ($title === '') {
                $data['position_title_id'] = null;
            } elseif ($position && mb_strtolower($position->title) === mb_strtolower($title)) {
                $data['position_title_id'] = $position->id;
            } else {
                $position = PositionTitle::where('is_active', true)->whereRaw('LOWER(title) = LOWER(?)', [$title])->orderBy('id')->first()
                    ?? PositionTitle::create(['title' => $title, 'is_active' => true]);
                $data['position_title_id'] = $position->id;
            }
        }

        return $data;
    }
}
