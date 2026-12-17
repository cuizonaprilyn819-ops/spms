<?php

namespace App\Http\Controllers;

use App\Models\Dpcr;
use App\Models\Office;
use App\Models\OfficeTarget;
use App\Models\Upcr;
use App\Models\User;
use App\Services\CommitmentPlanning;
use App\Services\PlanningOrganization;
use App\Services\TargetDocumentAi;
use App\Services\TargetHierarchy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UpcrController extends Controller
{
    public function index(): View
    {
        $query = Upcr::with(['dpcr.opcr.evaluationCycle', 'dpcr.opcr.office', 'dpcr.employee', 'employee', 'preparedBy'])->where(fn ($q) => $q->whereDoesntHave('commitmentPlan')->orWhereHas('commitmentPlan', fn ($p) => $p->whereIn('id', app(PlanningOrganization::class)->visiblePlanIds(request()->user()))));
        $user = request()->user();
        if ($user->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head'])) {
            $query->whereHas('employee', fn ($q) => $q->whereIn('office_id', app(\App\Services\TargetHierarchy::class)->managedOfficeIds($user)));
        }
        if ($user->hasRole('Campus Director') && $user->office?->campus) {
            $query->whereHas('employee.office', fn ($q) => $q->where('campus', $user->office->campus));
        }
        if ($user->hasRole('Employee')) {
            $query->where('employee_id', $user->id);
        }
        $upcrs = $query
            ->latest()
            ->paginate(10);

        return view('upcrs.index', compact('upcrs'));
    }

    public function create(): View
    {
        $user = request()->user();
        abort_unless($user->canPrepareOrganizationalReport('upcr'), 403);
        $office = $user->office;
        $path = app(PlanningOrganization::class)->ancestors($office);

        return view('upcrs.create', [
            'dpcrs' => Dpcr::with(['opcr.evaluationCycle', 'opcr.office', 'employee'])
                ->whereHas('opcr', fn ($query) => $query->whereIn('office_id', $path))
                ->whereHas('employee', fn ($query) => $query->whereIn('office_id', $path))
                ->orderByDesc('created_at')
                ->get(),
            'officeHead' => $this->officeHead($office),
            'office' => $office,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->canPrepareOrganizationalReport('upcr'), 403);
        $data = $request->validate([
            'dpcr_id' => ['required', 'integer', Rule::exists('dpcrs', 'id')],
            'success_indicators' => ['nullable', 'string', 'max:5000'],
            'targets' => ['nullable', 'string', 'max:5000'],
        ]);

        $dpcr = Dpcr::with('opcr')->findOrFail($data['dpcr_id']);
        CommitmentPlanning::legacyOnly($dpcr->opcr->evaluationCycle);
        $path = app(\App\Services\PlanningOrganization::class)->ancestors($request->user()->office);
        abort_unless(in_array((int) $dpcr->opcr->office_id, $path) && in_array((int) $dpcr->employee?->office_id, $path), 403);
        $officeHead = $this->officeHead($request->user()->office);
        if (! $officeHead) {
            throw ValidationException::withMessages(['office_head' => 'Configure your unit’s office head before creating a UPCR.']);
        }

        if (Upcr::where('dpcr_id', $dpcr->id)->where('employee_id', $officeHead->id)->exists()) {
            throw ValidationException::withMessages(['dpcr_id' => 'A UPCR already exists for this office head under the selected DPCR.']);
        }

        $dpcr->opcr->evaluationCycle->ensurePcrCreationOpen();
        $office = $request->user()->office;
        $assigned = OfficeTarget::where('evaluation_cycle_id', $dpcr->opcr->evaluation_cycle_id)
            ->whereNull('performance_target_id')
            ->whereHas('offices', fn ($offices) => $offices->whereKey($office->id))
            ->with(['offices' => fn ($offices) => $offices->whereKey($office->id)])
            ->orderBy('id')->get();
        $sourceLines = $assigned->map(function (OfficeTarget $target) {
            $quantity = $target->offices->first()->pivot->allocated_target_value;

            return $target->title.' — '.$target->success_indicator
                .($quantity === null ? '' : ' · Unit allocation '.$quantity.' '.$target->unit_of_measure);
        })->implode("\n");
        $sourceLines = \Illuminate\Support\Str::limit($sourceLines, 5000, '');
        $status = 'UPCR created successfully.';
        if ($sourceLines !== '') {
            $data['targets'] = $data['targets'] ?? $sourceLines;
            if (! filled($data['success_indicators'] ?? null)) {
                $data['success_indicators'] = $sourceLines;
                if (config('spms.ai.enabled') && config('spms.ai.api_key')) {
                    try {
                        $summary = app(TargetDocumentAi::class)->reportWording([
                            'office' => $office->name,
                            'success_indicators' => $sourceLines,
                        ], officeSummary: true);
                        $data['success_indicators'] = $summary['success_indicators'];
                        $status = 'UPCR draft created with an AI summary of your unit’s targets.';
                    } catch (\RuntimeException) {
                        $status = 'UPCR draft created with the assigned target wording. AI could not prepare the summary.';
                    }
                }
            }
        }
        $upcr = Upcr::create([
            ...$data,
            'title' => Upcr::FORM_TITLE,
            'employee_id' => $officeHead->id,
            'prepared_by' => $request->user()->id,
        ]);

        $assigned->each(fn ($target) => app(TargetHierarchy::class)->linkAvailableUpcrs($target));

        return redirect()
            ->route('upcrs.show', $upcr)
            ->with('status', $status);
    }

    private function officeHead(Office $office): ?User
    {
        $head = $office->head;

        return $head && (int) $head->office_id === $office->id ? $head : null;
    }

    public function show(Upcr $upcr): View|RedirectResponse
    {
        if ($upcr->commitmentPlan) {
            abort_unless(app(PlanningOrganization::class)->canView(request()->user(), $upcr->commitmentPlan), 403);

            return redirect()->route('planning.show', $upcr->commitmentPlan);
        }

        $viewer = request()->user();
        if ($viewer->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head', 'HR', 'HR Head', 'Planning Officer']) && ! $viewer->hasAnyRole(['Administrator', 'Planning Officer', 'Campus Director'])) {
            abort_unless(in_array((int) $upcr->employee?->office_id, app(\App\Services\TargetHierarchy::class)->managedOfficeIds($viewer)), 403);
        }
        return view('upcrs.show', [
            'upcr' => $upcr->load(['dpcr.opcr.evaluationCycle', 'dpcr.opcr.office', 'dpcr.employee', 'employee.office', 'preparedBy', 'approvedBy', 'statusHistories.actor']),
        ]);
    }
}
