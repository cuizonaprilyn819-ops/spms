<?php

namespace App\Http\Controllers;

use App\Models\{EvaluationCycle, Office, OfficeTarget, TargetProposal, User, WorkflowAudit};
use App\Notifications\EmployeeTargetAssignedNotification;
use App\Notifications\TargetProposalNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OfficeTargetProposalController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $query = TargetProposal::with('office.parentOffice')->where('proposal->kind', 'office_target');
        if ($user->hasRole('Campus Director') || ! $user->hasAnyRole(['Planning Officer', 'Administrator'])) {
            $query->where(function ($proposals) use ($user) {
                $proposals->where('submitted_by', $user->id)
                    ->orWhereHas('office.parentOffice', fn ($parent) => $parent->whereKey($user->office_id)
                        ->where(fn ($head) => $head->where('head_id', $user->id)
                            ->when($user->hasAnyRole(['Campus Director', 'Supervisor', 'Division Head', 'Unit Head', 'HR Head']), fn ($q) => $q->orWhereNull('head_id'))));
                if ($user->hasRole('Campus Director') && $user->office?->campus !== null) {
                    $proposals->orWhere(fn ($approved) => $approved->where('state', 'accepted')
                        ->whereHas('office', fn ($offices) => $offices->where('campus', $user->office->campus)));
                }
            });
        }

        $proposals = $query->latest()->paginate(15);
        $assignees = User::whereIn('id', $proposals->getCollection()->pluck('proposal.employee_id')->filter())->pluck('name', 'id');

        return view('office-target-proposals.index', compact('proposals', 'assignees'));
    }

    public function create(Request $request)
    {
        abort_unless($request->user()->canProposeOfficeTarget(), 403);
        $proposal = $request->filled('proposal_id') ? TargetProposal::findOrFail($request->integer('proposal_id')) : null;
        if ($proposal) abort_unless($proposal->submitted_by === $request->user()->id && $proposal->state === 'returned' && ($proposal->proposal['kind'] ?? '') === 'office_target', 403);
        $employeeTarget = $request->boolean('for_employee') || isset($proposal->proposal['employee_id']);
        abort_if($employeeTarget && ! $request->user()->canProposeEmployeeTarget(), 403);

        return view('office-target-proposals.create', [
            'proposal' => $proposal,
            'employeeTarget' => $employeeTarget,
            'employees' => $employeeTarget ? $this->employees($request->user()->office_id, $request->user()->id)->orderBy('name')->get() : collect(),
            'cycles' => EvaluationCycle::where('status', 'open')->where('planning_enabled', false)->orderByDesc('year')->get(),
        ]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->canProposeOfficeTarget(), 403);
        $data = $request->validate([
            'evaluation_cycle_id' => ['required', 'integer', 'exists:evaluation_cycles,id'],
            'proposal_id' => ['nullable', 'integer', 'exists:target_proposals,id'],
            'for_employee' => ['sometimes', 'boolean'],
            'employee_id' => ['required_if:for_employee,1', 'nullable', 'integer'],
            'program' => ['required', 'string', 'max:5000'],
            'program_outcome' => ['required', 'string', 'max:5000'],
            'title' => ['required', 'string', 'max:255'],
            'success_indicator' => ['required', 'string', 'max:5000'],
            'target_value' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99', 'decimal:0,2'],
            'unit_of_measure' => ['required', 'string', 'max:100'],
            'weight' => ['required', 'numeric', 'min:0.01', 'max:100', 'decimal:0,2'],
            'priority' => ['required', Rule::in(OfficeTarget::PRIORITIES)],
            'justification' => ['required', 'string', 'max:5000'],
        ]);
        $proposal = DB::transaction(function () use ($request, $data) {
            $cycle = EvaluationCycle::whereKey($data['evaluation_cycle_id'])->lockForUpdate()->firstOrFail();
            abort_unless($cycle->isOpen() && ! $cycle->planning_enabled, 422, 'For commitment-planning periods, use Commitment Planning → Propose a target upward.');
            $office = Office::whereKey($request->user()->office_id)->lockForUpdate()->firstOrFail();
            $request->user()->setRelation('office', $office);
            abort_unless($request->user()->canProposeOfficeTarget(), 403);
            if (isset($data['employee_id'])) {
                abort_unless($request->user()->canProposeEmployeeTarget()
                    && $this->employees($office->id, $request->user()->id)->whereKey($data['employee_id'])->exists(), 403);
            }
            $payload = [...collect($data)->except(['proposal_id', 'evaluation_cycle_id', 'for_employee'])->all(), 'kind' => 'office_target'];
            if (! empty($data['proposal_id'])) {
                $proposal = TargetProposal::whereKey($data['proposal_id'])->lockForUpdate()->firstOrFail();
                abort_unless($proposal->submitted_by === $request->user()->id && $proposal->office_id === $office->id && $proposal->state === 'returned' && ($proposal->proposal['kind'] ?? '') === 'office_target', 403);
                $proposal->update(['evaluation_cycle_id' => $cycle->id, 'review_office_id' => $office->parent_office_id ?: $office->id, 'proposal' => $payload, 'state' => 'pending', 'review_notes' => null]);
            } else {
                $proposal = TargetProposal::create(['evaluation_cycle_id' => $cycle->id, 'office_id' => $office->id, 'review_office_id' => $office->parent_office_id ?: $office->id, 'submitted_by' => $request->user()->id, 'proposal' => $payload]);
            }
            WorkflowAudit::record($proposal, 'Office head submitted target for approval', null, $proposal->toArray());
            return $proposal;
        });
        $parent = $proposal->office?->parentOffice;
        $reviewers = $parent ? User::where('office_id', $parent->id) : User::role(['Planning Officer', 'Administrator']);
        $reviewers->whereKeyNot($request->user()->id)->get()->filter(fn ($person) => $proposal->canReviewOfficeTarget($person))
            ->each(fn ($person) => $person->notify(new TargetProposalNotification($proposal->id, 'An office head submitted a target for approval.', route('office-target-proposals.index', [], false))));
        return redirect()->route('office-target-proposals.index')->with('status', 'Target submitted for approval.');
    }

    public function review(Request $request, TargetProposal $proposal)
    {
        abort_unless($proposal->canReviewOfficeTarget($request->user()), 403);
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'return', 'reject'])], 'review_notes' => ['required', 'string', 'max:5000']]);
        DB::transaction(function () use ($proposal, $request, $data) {
            $proposal = TargetProposal::whereKey($proposal->id)->lockForUpdate()->firstOrFail();
            abort_unless($proposal->canReviewOfficeTarget($request->user()), 403);
            if ($proposal->state === 'accepted' && $data['decision'] === 'approve') return;
            abort_unless($proposal->state === 'pending', 422, 'This proposal has already been reviewed.');
            $cycle = EvaluationCycle::whereKey($proposal->evaluation_cycle_id)->lockForUpdate()->firstOrFail();
            abort_unless($cycle->isOpen() && ! $cycle->planning_enabled, 422, 'The evaluation period is not open for this target.');
            $values = $proposal->proposal;
            if ($data['decision'] === 'approve') {
                $office = Office::whereKey($proposal->office_id)->lockForUpdate()->firstOrFail();
                abort_unless($office->is_active && (int) $office->campus === (int) config('hinunangan.campus_id'), 422, 'The proposing office is no longer active in this campus.');
                $employee = null;
                if (isset($values['employee_id'])) {
                    $employee = $this->employees($office->id, $proposal->submitted_by)->whereKey($values['employee_id'])->lockForUpdate()->first();
                    if (! $employee) {
                        throw ValidationException::withMessages(['employee_id' => 'The selected employee is no longer eligible. Return the target so the office head can select another employee.']);
                    }
                }
                $target = OfficeTarget::create([...collect($values)->only(['title', 'success_indicator', 'target_value', 'unit_of_measure', 'weight', 'priority'])->all(), 'created_by' => $request->user()->id, 'evaluation_cycle_id' => $cycle->id, 'start_date' => $cycle->periodStart()->toDateString(), 'deadline' => $cycle->periodEnd()->toDateString(), 'description' => $values['justification']]);
                $target->offices()->attach($office->id, ['allocated_target_value' => $values['target_value']]);
                if ($employee) {
                    $target->assignedEmployees()->attach($employee->id, [
                        'assigned_by' => $proposal->submitted_by,
                        'allocated_target_value' => $values['target_value'],
                    ]);
                    $employee->notify(new EmployeeTargetAssignedNotification($target, $proposal->author->name));
                }
                app(\App\Services\TargetHierarchy::class)->linkAvailableUpcrs($target);
                $values['approved_office_target_id'] = $target->id;
                $target->notifyAssignedSupervisors([$office->id]);
            }
            $proposal->update(['state' => match ($data['decision']) { 'approve' => 'accepted', 'return' => 'returned', default => 'rejected' }, 'proposal' => $values, 'review_notes' => $data['review_notes']]);
            WorkflowAudit::record($proposal, 'Office target proposal reviewed', null, $proposal->toArray());
            User::find($proposal->submitted_by)?->notify(new TargetProposalNotification($proposal->id, 'Your office target was '.$proposal->state.'. '.$data['review_notes'], route('office-target-proposals.index', [], false)));
        });
        return back()->with('status', 'Target review recorded.');
    }

    private function employees(int $officeId, int $headId): \Illuminate\Database\Eloquent\Builder
    {
        return User::role('Employee')->where('office_id', $officeId)->whereKeyNot($headId);
    }
}
