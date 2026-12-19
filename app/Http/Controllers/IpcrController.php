<?php

namespace App\Http\Controllers;

use App\Models\Ipcr;
use App\Models\OfficeTarget;
use App\Models\Upcr;
use App\Notifications\ApprovalNotification;
use App\Notifications\ReportWorkflowNotification;
use App\Services\CommitmentPlanning;
use App\Services\PlanningOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class IpcrController extends Controller
{
    public function index(): View
    {
        $query = Ipcr::with(['upcr:id,title,dpcr_id,opcr_id', 'upcr.dpcr:id,title', 'upcr.opcr:id,title',
            'officeTarget:id,title', 'employee:id,name', 'preparedBy:id,name'])
            ->where(fn ($q) => $q->whereDoesntHave('commitmentPlan')->orWhereHas('commitmentPlan', fn ($p) => $p->whereIn('id', app(PlanningOrganization::class)->visiblePlanIds(request()->user()))));
        $user = request()->user();
        if ($user->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head'])) {
            $query->forReportOffices(app(\App\Services\TargetHierarchy::class)->managedOfficeIds($user));
        }
        if ($user->hasRole('Campus Director') && $user->office?->campus) {
            $query->forReportOffices(\App\Models\Office::where('campus', $user->office->campus)->pluck('id')->all());
        }
        if (! $user->hasAnyRole(['Administrator', 'Planning Officer', 'HR', 'HR Head', 'HRM Office II', 'Campus Director', 'Supervisor', 'Division Head', 'Unit Head'])) {
            $query->where('employee_id', $user->id);
        }
        $ipcrs = $query
            ->latest()
            ->paginate(10);

        return view('ipcrs.index', compact('ipcrs'));
    }

    public function create(): View
    {
        abort_unless(request()->user()->office_id, 403, 'An office assignment is required before preparing an IPCR.');
        $sourceTarget = null;
        $sourceUpcr = null;
        $individualIndicator = null;
        $planningSource = [];
        if (request()->filled('office_target_id')) {
            $sourceTarget = OfficeTarget::findOrFail(request()->integer('office_target_id'));
            $assignment = app(\App\Services\ReportTargetContext::class)->individualAssignment($sourceTarget->id, request()->user()->id, request()->user()->office_id);
            abort_unless($assignment, 403);
            $individualIndicator = $sourceTarget->success_indicator;
            if ($assignment['quantity'] !== null && (float) $assignment['quantity'] !== (float) $sourceTarget->target_value) {
                $quantity = rtrim(rtrim(number_format((float) $assignment['quantity'], 2, '.', ''), '0'), '.');
                $individualIndicator = 'I will complete my assigned share of '.$quantity.' '.$assignment['unit_of_measure'].' within the rating period.';
            }
            $sourceUpcr = app(\App\Services\TargetHierarchy::class)->findUpcr($sourceTarget, request()->user());
            $planningSource = app(\App\Services\ReportTargetContext::class)->planningSource($sourceTarget);
        }

        return view('ipcrs.create', [
            'sourceTarget' => $sourceTarget,
            'sourceUpcr' => $sourceUpcr,
            'individualIndicator' => $individualIndicator,
            'planningSource' => $planningSource,
            'upcrs' => Upcr::with(['dpcr.opcr.evaluationCycle', 'opcr.evaluationCycle', 'dpcr.opcr.office', 'opcr.office', 'employee'])
                ->forReportOffices([request()->user()->office_id])
                ->where('status', Upcr::STATUS_APPROVED)
                ->orderByDesc('created_at')
                ->get(),
            'employees' => request()->user()->reportAssignees()->with('office')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if ($request->filled('office_target_id')) {
            $data = $request->validate(['office_target_id' => ['required', 'integer'], 'title' => ['required', 'string', 'max:255'], 'success_indicators' => ['required', 'string', 'max:5000'], 'targets' => ['nullable', 'string', 'max:5000']]);
            $target = OfficeTarget::findOrFail($data['office_target_id']);
            CommitmentPlanning::legacyOnly($target->evaluationCycle);
            abort_unless(app(\App\Services\ReportTargetContext::class)->individualAssignment($target->id, $request->user()->id, $request->user()->office_id), 403);
            [$ipcr, $status] = \Illuminate\Support\Facades\DB::transaction(function () use ($target, $request, $data) {
                $status = 'IPCR prepared from your assigned target.';
                OfficeTarget::whereKey($target->id)->lockForUpdate()->firstOrFail();
                if (! Ipcr::where('office_target_id', $target->id)->where('employee_id', $request->user()->id)->exists()) $target->evaluationCycle?->ensurePcrCreationOpen();
                $hierarchy = app(\App\Services\TargetHierarchy::class);
                $hierarchy->linkAvailableUpcrs($target);
                $upcr = $hierarchy->findUpcr($target, $request->user());
                $ipcr = Ipcr::firstOrCreate(['office_target_id' => $target->id, 'employee_id' => $request->user()->id], [...$data, 'office_id' => $request->user()->office_id, 'upcr_id' => $upcr?->id, 'prepared_by' => $request->user()->id, 'status' => Ipcr::STATUS_DRAFT]);
                abort_unless($ipcr->responsibleOffice()?->id === $request->user()->office_id, 403);
                if ($ipcr->wasRecentlyCreated) {
                    $source = app(\App\Services\ReportTargetContext::class)->source($ipcr);
                    $context = [...$source, 'source' => $source];
                    if (config('spms.ai.enabled') && config('spms.ai.api_key')) {
                        try {
                            $wording = app(\App\Services\TargetDocumentAi::class)->reportWording($source);
                            $context = [...$context, ...$wording, 'paraphrased_at' => now()->toIso8601String()];
                            $ipcr->fill(['success_indicators' => $wording['success_indicators'], 'targets' => $wording['success_indicators']]);
                        } catch (\RuntimeException) {
                            $status = 'IPCR saved with your wording. The automatic rewrite could not be verified.';
                        }
                    }
                    $ipcr->forceFill(['target_context' => json_encode($context, JSON_THROW_ON_ERROR)])->save();
                }
                if ($upcr && ! $ipcr->upcr_id && $ipcr->isEditableBy($request->user()->id)) $ipcr->update(['upcr_id' => $upcr?->id]);
                return [$ipcr, $status];
            });

            return redirect()->route('ipcrs.show', $ipcr)->with('status', $status);
        }
        abort_unless($request->user()->office_id, 403, 'An office assignment is required before preparing an IPCR.');
        if (! $request->user()->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head'])) {
            $request->merge(['employee_id' => $request->user()->id]);
        }
        $data = $request->validate([
            'upcr_id' => ['required', 'integer', Rule::exists('upcrs', 'id')],
            'employee_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'title' => ['required', 'string', 'max:255'],
            'success_indicators' => ['nullable', 'string', 'max:5000'],
            'targets' => ['nullable', 'string', 'max:5000'],
        ]);

        $upcr = Upcr::with(['dpcr.opcr', 'opcr'])->findOrFail($data['upcr_id']);
        CommitmentPlanning::legacyOnly($upcr->campusOpcr()?->evaluationCycle);
        abort_unless($request->user()->reportAssignees()->whereKey($data['employee_id'])->exists(), 403);
        abort_unless((int) $upcr->responsibleOffice()?->id === (int) $request->user()->office_id && $upcr->isApproved(), 403);

        $request->validate([
            'employee_id' => [
                Rule::unique('ipcrs', 'employee_id')
                    ->where('upcr_id', $request->integer('upcr_id'))->whereNull('office_target_id'),
            ],
        ]);

        $upcr->campusOpcr()?->evaluationCycle?->ensurePcrCreationOpen();
        $ipcr = Ipcr::create([
            ...$data,
            'office_id' => $request->user()->office_id,
            'status' => Ipcr::STATUS_DRAFT,
            'prepared_by' => $request->user()->id,
        ]);

        return redirect()
            ->route('ipcrs.show', $ipcr)
            ->with('status', 'IPCR created successfully.');
    }

    public function show(Ipcr $ipcr): View|RedirectResponse
    {
        if ($ipcr->commitmentPlan) {
            abort_unless(app(PlanningOrganization::class)->canView(request()->user(), $ipcr->commitmentPlan), 403);

            return redirect()->route('planning.show', $ipcr->commitmentPlan);
        }
        abort_unless(Ipcr::legacyVisibleTo(request()->user())->whereKey($ipcr->id)->exists(), 403);

        $review = app(\App\Services\TargetMovReview::class);
        $mov = $ipcr->office_target_id ? $review->submittedFile($ipcr) : null;
        $supportingFiles = $mov ? app(\App\Services\EvidenceFiles::class)->group($mov)
            ->filter(fn ($file) => $review->canViewFile(request()->user(), $file)) : collect();
        $context = json_decode($ipcr->getRawOriginal('target_context') ?? 'null', true) ?? [];
        $submitted = in_array($ipcr->status, [Ipcr::STATUS_SUBMITTED, Ipcr::STATUS_RESUBMITTED, Ipcr::STATUS_APPROVED], true);
        return view('ipcrs.show', [
            'ipcr' => $ipcr->load(['upcr.dpcr.opcr.evaluationCycle', 'upcr.opcr.evaluationCycle', 'upcr.dpcr.opcr.office', 'upcr.opcr.office', 'employee.office', 'preparedBy', 'approvedBy', 'statusHistories.actor']),
            'supportingFiles' => $supportingFiles,
            'actualAccomplishment' => $submitted && array_key_exists('submitted_accomplishment', $context)
                ? $context['submitted_accomplishment'] : ($mov?->analysis?->isReady() ? $mov->analysis->statement : ''),
            'evidenceRemarks' => $submitted && isset($context['submitted_evidence_remarks'])
                ? $context['submitted_evidence_remarks'] : $mov?->analysis?->evidenceRemarks(),
        ]);
    }

    public function approve(Request $request, Ipcr $ipcr): RedirectResponse
    {
        if ($ipcr->office_target_id || $ipcr->office_id) {
            return app(ReportWorkflowController::class)->approve($request, 'ipcr', $ipcr->id);
        }
        abort_unless($request->user()->hasAnyRole(['Administrator', 'Campus Director', 'Supervisor', 'Division Head', 'Unit Head']), 403);

        if ($ipcr->isApproved()) {
            return redirect()
                ->route('ipcrs.show', $ipcr)
                ->with('status', 'IPCR is already approved.');
        }

        $ipcr->update([
            'status' => Ipcr::STATUS_APPROVED,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);

        $ipcr->preparedBy?->notify(new ApprovalNotification('IPCR', $ipcr));
        if ((int) $ipcr->employee_id !== (int) $ipcr->prepared_by) {
            $ipcr->employee?->notify(new ReportWorkflowNotification('IPCR', $ipcr, 'approved'));
        }

        return redirect()
            ->route('ipcrs.show', $ipcr)
            ->with('status', 'IPCR approved successfully.');
    }
}
