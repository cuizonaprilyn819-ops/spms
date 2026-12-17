<?php

namespace App\Http\Controllers;

use App\Models\CommitmentPlan;
use App\Models\Office;
use App\Models\User;
use App\Services\PlanningOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class OfficeController extends Controller
{
    public function index(Request $request): View
    {
        $campus = config('hinunangan.campus_id');
        $search = trim($request->validate(['search' => ['nullable', 'string', 'max:150']])['search'] ?? '');
        $offices = Office::where('campus', $campus)
            ->when($search !== '', fn ($offices) => $offices->where(fn ($matches) => $matches
                ->whereLike('name', '%'.$search.'%')
                ->orWhereLike('code', '%'.$search.'%')
                ->orWhereLike('description', '%'.$search.'%')))
            ->withCount('employees')
            ->latest()->orderByDesc('id')
            ->paginate(10)->appends($search === '' ? [] : ['search' => $search]);

        return view('offices.index', compact('offices', 'campus', 'search'));
    }

    public function create(): View
    {
        return view('offices.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedData($request);
        if (isset($data['parent_office_id'])) {
            $data['planning_reviewer_id'] = Office::findOrFail($data['parent_office_id'])->head_id;
        }
        Office::create([...$data, 'campus' => config('hinunangan.campus_id')]);

        return redirect()
            ->route('offices.index')
            ->with('status', 'Office added successfully.');
    }

    public function edit(Office $office): View
    {
        $personnel = $office->employees()->orderBy('name')->get(['id', 'name', 'planning_duties']);

        return view('offices.edit', compact('office', 'personnel'));
    }

    public function update(Request $request, Office $office): RedirectResponse
    {
        $data = $this->validatedData($request, $office);
        DB::transaction(function () use ($office, $data) {
            Office::orderBy('id')->lockForUpdate()->get();
            $office->refresh();
            if (array_key_exists('parent_office_id', $data) && (int) $office->parent_office_id !== (int) $data['parent_office_id']) {
                $branch = Office::all()->filter(fn ($o) => in_array($office->id, app(PlanningOrganization::class)->ancestors($o), true))->modelKeys();
                abort_if(CommitmentPlan::whereIn('office_id', $branch)->exists(), 422, 'This branch has commitment plans. Configure a new office rather than changing its historical reporting structure.');
                $data['hierarchy_verified_at'] = null;
            }
            if (isset($data['parent_office_id'])) {
                $parent = Office::findOrFail($data['parent_office_id']);
                if (in_array($office->id, app(PlanningOrganization::class)->ancestors($parent))) {
                    throw ValidationException::withMessages(['parent_office_id' => 'An office cannot report to itself or a descendant.']);
                }
            }
            $parentId = array_key_exists('parent_office_id', $data) ? $data['parent_office_id'] : $office->parent_office_id;
            if ($parentId || $office->parent_office_id) {
                $data['planning_reviewer_id'] = $parentId ? Office::findOrFail($parentId)->head_id : null;
            }
            $office->update($data);
            if ($office->wasChanged('head_id')) {
                Office::where('parent_office_id', $office->id)->update(['planning_reviewer_id' => $office->head_id]);
            }
        });

        return redirect()
            ->route('offices.index')
            ->with('status', 'Office updated successfully.');
    }

    public function destroy(Office $office): RedirectResponse
    {
        $office->delete();

        return redirect()
            ->route('offices.index')
            ->with('status', 'Office deleted successfully.');
    }

    /**
     * @return array{name: string, code?: string|null, description?: string|null}
     */
    private function validatedData(Request $request, ?Office $office = null): array
    {
        return $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('offices', 'name')->ignore($office),
            ],
            'code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('offices', 'code')->ignore($office),
            ],
            'description' => ['nullable', 'string', 'max:1000'],
            'head_id' => ['nullable', 'integer', function ($attribute, $value, $fail) use ($office) {
                if (! $office || ! User::whereKey($value)->where('office_id', $office->id)
                    ->role(['Campus Director', 'Division Head', 'Unit Head', 'Supervisor', 'HR Head'])->exists()) {
                    $fail('Select a head who belongs to this office.');
                }
            }],
            'parent_office_id' => ['nullable', 'integer', Rule::exists('offices', 'id')->where('is_active', true)->when(! $office || $office->organization_scope === 'legacy', fn ($q) => $q->where('campus', $office?->campus ?? config('hinunangan.campus_id')))],
        ]);
    }
}
