<?php

namespace App\Http\Controllers;

use App\Models\{Dpcr, Evaluation, Ipcr, Upcr};
use App\Models\PerformanceTarget;
use App\Models\User;
use App\Notifications\EvaluationNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class EvaluationController extends Controller
{
    public function index(): View
    {
        $query = Evaluation::with(['employee.office', 'performanceTarget.targetable', 'ipcr.officeTarget', 'ratedBy']);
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
        $user = request()->user();
        if ($user->hasRole('Campus Director')) {
            $targets = $this->approvedHeadTargets($user)->with('targetable')->get()->map(fn ($target) => [
                'key' => 'performance:'.$target->id, 'employee' => $target->targetable->employee_id,
                'title' => $target->target, 'weight' => $target->weight,
            ]);
            $assigned = $this->approvedHeadAssignments($user)->with('officeTarget')->get()->map(fn ($report) => [
                'key' => 'assignment:'.$report->id, 'employee' => $report->employee_id,
                'title' => $report->officeTarget->title, 'weight' => $report->officeTarget->weight,
            ]);
            $directorTargets = $targets->concat($assigned)->sortBy('title')->values();

            return view('evaluations.create', [
                'directorTargets' => $directorTargets,
                'employees' => $this->campusHeads($user)->whereKey($directorTargets->pluck('employee')->unique())
                    ->with('office')->orderBy('name')->get(),
            ]);
        }

        $employees = User::with('office')->role('Employee');
        if ($user->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head'])) {
            $employees->where('office_id', $user->office_id);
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
        if ($request->user()->hasRole('Campus Director')) {
            return $this->storeDirectorRating($request);
        }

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
        abort_if($target->targetable instanceof \App\Models\Opcr && $target->targetable->internalReviewOnly(), 422, 'Use the campus OPCR review to rate this target.');
        abort_if($target->commitment_plan_id, 422, 'Record commitment reviewer ratings in Commitment Planning.');
        abort_if($target->targetable instanceof \App\Models\Ipcr && app(\App\Services\TargetMovReview::class)->required($target->targetable->officeTarget),
            422, 'Rate this assigned target through its IPCR.');
        $employee = User::with('office')->findOrFail($data['employee_id']);
        if ($request->user()->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head'])) {
            abort_unless((int) $employee->office_id === (int) $request->user()->office_id, 403);
        }
        return $this->saveRating($request, $data, (float) $target->weight);
    }

    private function campusHeads(User $director): Builder
    {
        $office = $director->office;

        return User::officeHeads()->whereKeyNot($director->id)->whereHas('office', function ($offices) use ($office, $director) {
            $offices->whereHas('parentOffice', fn ($parent) => $parent->whereKey($office?->id)
                ->where(fn ($head) => $head->where('head_id', $director->id)->orWhereNull('head_id')));
            if ($office?->campus_id !== null) {
                $offices->where('campus_id', $office->campus_id);
            } else {
                $offices->whereNotNull('campus')->where('campus', $office?->campus);
            }
        });
    }

    private function approvedHeadTargets(User $director): Builder
    {
        return PerformanceTarget::whereNull('commitment_plan_id')->whereHasMorph('targetable', [Ipcr::class, Dpcr::class, Upcr::class],
            fn ($report) => $report->where('status', Ipcr::STATUS_APPROVED)
                ->whereIn('employee_id', $this->campusHeads($director)->select('users.id'))
                ->when($report->getModel() instanceof Ipcr, fn ($ipcr) => $ipcr->whereNull('office_target_id')));
    }

    private function approvedHeadAssignments(User $director): Builder
    {
        return Ipcr::where('status', Ipcr::STATUS_APPROVED)
            ->whereIn('employee_id', $this->campusHeads($director)->select('users.id'))
            ->whereHas('officeTarget.assignedEmployees', fn ($people) => $people->whereColumn('users.id', 'ipcrs.employee_id')
                ->whereNotNull('office_target_employee.accepted_at'));
    }

    private function storeDirectorRating(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'director_target' => ['required', 'string', 'regex:/^(performance|assignment):[1-9][0-9]*$/'],
            'quality_rating' => ['required', 'numeric', 'min:1', 'max:5'],
            'efficiency_rating' => ['required', 'numeric', 'min:1', 'max:5'],
            'timeliness_rating' => ['required', 'numeric', 'min:1', 'max:5'],
            'remarks' => ['nullable', 'string', 'max:5000'],
        ]);
        [$type, $id] = explode(':', $data['director_target']);
        unset($data['director_target']);
        if ($type === 'assignment') {
            $report = $this->approvedHeadAssignments($request->user())->with('officeTarget')->find($id);
            abort_unless($report && (int) $report->employee_id === (int) $data['employee_id'], 403);
            $data['ipcr_id'] = $report->id;
            $weight = $report->officeTarget->weight;
            $exists = Evaluation::where('ipcr_id', $report->id)->exists();
        } else {
            $target = $this->approvedHeadTargets($request->user())->with('targetable')->find($id);
            abort_unless($target && (int) $target->targetable->employee_id === (int) $data['employee_id'], 403);
            $data['performance_target_id'] = $target->id;
            $weight = $target->weight;
            $exists = $target->evaluations()->where('employee_id', $data['employee_id'])->exists();
        }
        if ($exists) {
            throw \Illuminate\Validation\ValidationException::withMessages(['director_target' => 'This target already has an evaluation for this office head.']);
        }

        return $this->saveRating($request, $data, (float) $weight);
    }

    private function saveRating(Request $request, array $data, float $weight): RedirectResponse
    {
        $average = Evaluation::computeAverage(
            (float) $data['quality_rating'],
            (float) $data['efficiency_rating'],
            (float) $data['timeliness_rating'],
        );

        $evaluation = Evaluation::create([
            ...$data,
            'rating' => $average,
            'computed_rating' => Evaluation::computeRating($average, $weight),
            'adjectival_rating' => Evaluation::adjectivalRating($average),
            'rated_by' => $request->user()->id,
        ]);

        $evaluation->employee?->notify(new EvaluationNotification($evaluation->load(['performanceTarget', 'ipcr.officeTarget'])));

        return redirect()
            ->route('evaluations.show', $evaluation)
            ->with('status', 'Employee evaluation saved successfully.');
    }

    public function show(Evaluation $evaluation): View
    {
        return view('evaluations.show', [
            'evaluation' => $evaluation->load(['employee.office', 'performanceTarget.targetable', 'ipcr.officeTarget', 'ratedBy']),
        ]);
    }
}
