<?php

namespace App\Http\Controllers;

use App\Models\Dpcr;
use App\Models\Opcr;
use App\Models\User;
use App\Notifications\ApprovalNotification;
use App\Services\CommitmentPlanning;
use App\Services\PlanningOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class DpcrController extends Controller
{
    public function index(): View
    {
        $query = Dpcr::with(['opcr.evaluationCycle', 'opcr.office', 'employee', 'preparedBy', 'approvedBy'])->where(fn ($q) => $q->whereDoesntHave('commitmentPlan')->orWhereHas('commitmentPlan', fn ($p) => $p->whereIn('id', app(PlanningOrganization::class)->visiblePlanIds(request()->user()))));

        if ($this->isOfficeScoped(request())) {
            $query->forReportOffices(app(\App\Services\TargetHierarchy::class)->managedOfficeIds(request()->user()));
        }

        $dpcrs = $query
            ->latest()
            ->paginate(10);

        return view('dpcrs.index', compact('dpcrs'));
    }

    public function create(): View
    {
        abort_unless(request()->user()->canPrepareOrganizationalReport('dpcr'), 403);
        $opcrs = Opcr::with(['evaluationCycle', 'office'])->orderByDesc('created_at');
        $officeId = request()->user()->office_id;
        $opcrs->whereIn('office_id', app(\App\Services\PlanningOrganization::class)->ancestors(request()->user()->office))->whereIn('status', Opcr::finishedStatuses());

        return view('dpcrs.create', [
            'opcrs' => $opcrs->get(),
            'employees' => User::where(fn ($people) => $people->where('office_id', $officeId)
                ->orWhereHas('secondaryOfficeAppointment', fn ($appointment) => $appointment->where('office_id', $officeId)))
                ->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->canPrepareOrganizationalReport('dpcr'), 403);
        $data = $request->validate([
            'opcr_id' => ['required', 'integer', Rule::exists('opcrs', 'id')],
            'employee_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'title' => ['required', 'string', 'max:255'],
            'success_indicators' => ['nullable', 'string', 'max:5000'],
            'targets' => ['nullable', 'string', 'max:5000'],
        ]);

        $opcr = Opcr::findOrFail($data['opcr_id']);
        CommitmentPlanning::legacyOnly($opcr->evaluationCycle);
        $employee = User::findOrFail($data['employee_id']);

        $officeId = (int) $request->user()->office_id;
        $reportingPath = app(\App\Services\PlanningOrganization::class)->ancestors($request->user()->office);
        abort_unless(in_array((int) $opcr->office_id, $reportingPath) && $employee->belongsToOffice($officeId) && $opcr->isFinished(), 403);
        if (Dpcr::where('opcr_id', $opcr->id)->where('employee_id', $employee->id)->forReportOffices([$officeId])->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['employee_id' => 'A DPCR already exists for this person and office under the selected OPCR.']);
        }

        $opcr->evaluationCycle->ensurePcrCreationOpen();
        $dpcr = Dpcr::create([
            ...$data,
            'office_id' => $officeId,
            'status' => Dpcr::STATUS_DRAFT,
            'prepared_by' => $request->user()->id,
        ]);
        $targets = app(\App\Services\PcrTargetMatrix::class)->legacyTargets($dpcr);
        if (! filled($dpcr->success_indicators) && $targets->isNotEmpty()) {
            $source = app(\App\Services\OrganizationalPcrReview::class)->draftSource($dpcr, $targets);
            $wording = [];
            if (config('spms.ai.enabled') && config('spms.ai.api_key')) {
                try {
                    $wording = app(\App\Services\TargetDocumentAi::class)->reportWording($source, officeSummary: true);
                    $wording['paraphrased_at'] = now()->toIso8601String();
                } catch (\RuntimeException) {
                    // The source target wording is still available for review.
                }
            }
            $dpcr->forceFill(['success_indicators' => $wording['success_indicators'] ?? $source['success_indicators'],
                'target_context' => json_encode([...$wording, 'source' => $source], JSON_THROW_ON_ERROR)])->save();
        }

        return redirect()
            ->route('dpcrs.show', $dpcr)
            ->with('status', 'DPCR created successfully.');
    }

    public function show(Dpcr $dpcr): View|RedirectResponse
    {
        if ($dpcr->commitmentPlan) {
            abort_unless(app(PlanningOrganization::class)->canView(request()->user(), $dpcr->commitmentPlan), 403);

            return redirect()->route('planning.show', $dpcr->commitmentPlan);
        }
        $this->authorizeOfficeAccess(request(), $dpcr);

        return view('dpcrs.show', [
            'dpcr' => $dpcr->load(['opcr.evaluationCycle', 'opcr.office', 'employee.office', 'preparedBy', 'approvedBy', 'statusHistories.actor']),
        ]);
    }

    public function approve(Request $request, Dpcr $dpcr): RedirectResponse
    {
        if ($dpcr->office_id) {
            return app(ReportWorkflowController::class)->approve($request, 'dpcr', $dpcr->id);
        }
        abort_unless($request->user()->hasAnyRole(['Administrator', 'Campus Director', 'Supervisor', 'Division Head', 'Unit Head']), 403);

        $this->authorizeOfficeAccess($request, $dpcr);

        if ($dpcr->isApproved()) {
            return redirect()
                ->route('dpcrs.show', $dpcr)
                ->with('status', 'DPCR is already approved.');
        }

        $dpcr->update([
            'status' => Dpcr::STATUS_APPROVED,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);

        $dpcr->preparedBy?->notify(new ApprovalNotification('DPCR', $dpcr));

        return redirect()
            ->route('dpcrs.show', $dpcr)
            ->with('status', 'DPCR approved successfully.');
    }

    private function isOfficeScoped(Request $request): bool
    {
        return $request->user()->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head'])
            && ! $request->user()->hasAnyRole(['Administrator', 'Planning Officer', 'HR', 'HR Head', 'Campus Director']);
    }

    private function authorizeOfficeAccess(Request $request, Dpcr $dpcr): void
    {
        if ($this->isOfficeScoped($request)) {
            abort_unless(in_array((int) $dpcr->responsibleOffice()?->id, app(\App\Services\TargetHierarchy::class)->managedOfficeIds($request->user())), 403);
        }
    }
}
