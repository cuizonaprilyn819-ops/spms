<?php

namespace App\Http\Controllers;

use App\Models\Evaluation;
use App\Models\PerformanceTarget;
use App\Models\User;
use App\Notifications\EvaluationNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class EvaluationController extends Controller
{
    public function index(): View
    {
        $query = Evaluation::with(['employee.office', 'performanceTarget.targetable', 'ratedBy']);
        $user = request()->user();
        if ($user->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head'])) {
            $query->whereHas('employee', fn ($q) => $q->where('office_id', $user->office_id));
        }
        if ($user->hasRole('Campus Director') && $user->office?->campus) {
            $query->whereHas('employee.office', fn ($q) => $q->where('campus', $user->office->campus));
        }
        $evaluations = $query
            ->latest()
            ->paginate(10);

        return view('evaluations.index', compact('evaluations'));
    }

    public function create(): View
    {
        $employees = User::with('office')->role('Employee');
        $user = request()->user();
        if ($user->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head'])) {
            $employees->where('office_id', $user->office_id);
        }
        if ($user->hasRole('Campus Director') && $user->office?->campus) {
            $employees->whereHas('office', fn ($q) => $q->where('campus', $user->office->campus));
        }

        return view('evaluations.create', [
            'employees' => $employees->orderBy('name')->get(),
            'targets' => PerformanceTarget::with('targetable')
                ->whereNull('commitment_plan_id')
                ->latest()
                ->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'performance_target_id' => [
                'required',
                'integer',
                Rule::exists('performance_targets', 'id'),
                Rule::unique('evaluations', 'performance_target_id')
                    ->where(fn ($query) => $query->where('employee_id', $request->integer('employee_id'))),
            ],
            'quality_rating' => ['required', 'numeric', 'min:1', 'max:5'],
            'efficiency_rating' => ['required', 'numeric', 'min:1', 'max:5'],
            'timeliness_rating' => ['required', 'numeric', 'min:1', 'max:5'],
            'remarks' => ['nullable', 'string', 'max:5000'],
        ]);

        $target = PerformanceTarget::findOrFail($data['performance_target_id']);
        abort_if($target->commitment_plan_id, 422, 'Record commitment reviewer ratings in Commitment Planning.');
        abort_if($target->targetable instanceof \App\Models\Ipcr && app(\App\Services\TargetMovReview::class)->required($target->targetable->officeTarget),
            422, 'Rate this assigned target through its IPCR after the Planning Officer approves the MOV.');
        $employee = User::with('office')->findOrFail($data['employee_id']);
        if ($request->user()->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head'])) {
            abort_unless((int) $employee->office_id === (int) $request->user()->office_id, 403);
        }
        if ($request->user()->hasRole('Campus Director') && $request->user()->office?->campus) {
            abort_unless($employee->office?->campus === $request->user()->office->campus, 403);
        }
        $average = Evaluation::computeAverage(
            (float) $data['quality_rating'],
            (float) $data['efficiency_rating'],
            (float) $data['timeliness_rating'],
        );

        $evaluation = Evaluation::create([
            ...$data,
            'rating' => $average,
            'computed_rating' => Evaluation::computeRating($average, (float) $target->weight),
            'adjectival_rating' => Evaluation::adjectivalRating($average),
            'rated_by' => $request->user()->id,
        ]);

        $evaluation->employee?->notify(new EvaluationNotification($evaluation->load('performanceTarget')));

        return redirect()
            ->route('evaluations.show', $evaluation)
            ->with('status', 'Employee evaluation saved successfully.');
    }

    public function show(Evaluation $evaluation): View
    {
        return view('evaluations.show', [
            'evaluation' => $evaluation->load(['employee.office', 'performanceTarget.targetable', 'ratedBy']),
        ]);
    }
}
