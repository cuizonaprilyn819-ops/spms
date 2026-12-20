<?php

namespace App\Http\Controllers;

use App\Models\CommitmentPlan;
use App\Models\EvaluationCycle;
use App\Models\Office;
use App\Models\OfficeTarget;
use App\Models\TargetConflictScan;
use App\Models\TargetDocument;
use App\Models\TargetDocumentDraft;
use App\Models\TargetScopeDraft;
use App\Models\User;
use App\Models\WorkflowAudit;
use App\Notifications\EmployeeTargetAssignedNotification;
use App\Services\CommitmentPlanning;
use App\Services\GuidedTargetPlanning;
use App\Services\OpcrWorkspace;
use App\Services\PlanningOrganization;
use App\Services\TargetConflictReview;
use App\Services\TargetDocumentAi;
use App\Services\TargetHierarchy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TargetDocumentController extends Controller
{
    public function __construct(private OpcrWorkspace $workspace) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $roots = $this->workspace->roots($user);
        abort_unless($user->hasAnyRole(['Administrator', 'Planning Officer']) || $roots->isNotEmpty(), 403);
        $documents = $this->workspace->documents($user, $roots)
            ->with(['uploader:id,name', 'workspaceOffice:id,name', 'evaluationCycle'])
            ->withCount(['drafts', 'drafts as remaining_count' => fn ($drafts) => $drafts
                ->whereNull('performance_target_id')->whereNull('office_target_id')])
            ->latest('id')->paginate(10);

        return view('target-documents.index', [
            'documents' => $documents,
        ]);
    }

    public function manual(Request $request)
    {
        $data = $request->validate([
            'evaluation_cycle_id' => ['required', Rule::exists('evaluation_cycles', 'id')->where('status', EvaluationCycle::STATUS_OPEN)],
            'title' => ['required', 'string', 'max:255'],
            'success_indicator' => ['required', 'string', 'max:5000'],
            'target_value' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99', 'decimal:0,2'],
            'unit_of_measure' => ['required', 'string', 'max:100'],
            'source_excerpt' => ['nullable', 'string', 'max:5000'],
        ]);

        $draft = DB::transaction(function () use ($request, $data) {
            $cycle = EvaluationCycle::whereKey($data['evaluation_cycle_id'])->lockForUpdate()->firstOrFail();
            abort_unless($cycle->isOpen(), 422, 'The evaluation period has closed.');
            $source = TargetDocument::create([
                'created_by' => $request->user()->id,
                'evaluation_cycle_id' => $cycle->id,
                'original_name' => 'Manual entry',
                'path' => '',
                'mime_type' => 'text/plain',
                'status' => 'review',
            ]);

            return $source->drafts()->create(['proposal' => [
                'title' => $data['title'],
                'success_indicator' => $data['success_indicator'],
                'target_value' => $data['target_value'],
                'unit_of_measure' => $data['unit_of_measure'],
                'source_excerpt' => $data['source_excerpt'] ?? '',
                'suggested_offices' => [],
                'classification_reason' => 'Entered manually',
                'cd_only' => false,
                'deadline' => $cycle->periodEnd()->toDateString(),
                'weight' => null,
            ]]);
        });

        return redirect()->route('target-drafts.review', $draft);
    }

    public function store(Request $request)
    {
        $upload = $request->file('file');
        if ($upload instanceof \Illuminate\Http\UploadedFile && in_array($upload->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            $limit = round(TargetDocument::uploadLimitBytes() / 1024 / 1024, 2);
            throw ValidationException::withMessages(['file' => "This document exceeds the server’s {$limit} MB upload limit."]);
        }
        $data = $request->validate([
            'evaluation_cycle_id' => ['required', Rule::exists('evaluation_cycles', 'id')->where('status', EvaluationCycle::STATUS_OPEN)],
            'file' => ['required', 'file', 'mimes:pdf,doc,docx,xls,xlsx', 'extensions:pdf,doc,docx,xls,xlsx', 'max:'.TargetDocument::MAX_UPLOAD_KIB],
            'workspace_office_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $file = $data['file'];
        $hash = hash_file('sha256', $file->getRealPath());
        $path = $file->store('target-documents', 'local');
        abort_unless($path, 500, 'The document could not be stored.');
        $mime = match (strtolower($file->getClientOriginalExtension())) {
            'pdf' => 'application/pdf', 'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls' => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        };
        try {
            $document = DB::transaction(function () use ($request, $data, $file, $path, $mime, $hash) {
                $cycle = EvaluationCycle::whereKey($data['evaluation_cycle_id'])->lockForUpdate()->firstOrFail();
                abort_unless($cycle->isOpen(), 422, 'The evaluation period has closed.');

                $user = $request->user();
                $root = $this->workspace->uploadRoot($user, $cycle, $data['workspace_office_id'] ?? null);
                if ($root) $cycle->ensurePcrCreationOpen();

                // The period lock serializes both uploaders. Never move a private file into a shared workspace.
                $sameFile = TargetDocument::where('evaluation_cycle_id', $cycle->id)->where('content_hash', $hash);
                if ($root && ($shared = (clone $sameFile)->where('workspace_office_id', $root->id)->first())) {
                    return $shared;
                }
                if ($owned = $sameFile->where('created_by', $user->id)->first()) {
                    if ($owned->workspace_office_id !== $root?->id) {
                        throw ValidationException::withMessages(['file' => 'This file already exists in another workspace or your private uploads. Open the original in Previously uploaded documents.']);
                    }
                    return $owned;
                }
                $document = TargetDocument::create([
                    'created_by' => $request->user()->id,
                    'workspace_office_id' => $root?->id,
                    'evaluation_cycle_id' => $cycle->id,
                    'content_hash' => $hash,
                    'original_name' => basename($file->getClientOriginalName()), 'path' => $path, 'mime_type' => $mime,
                ]);
                if ($root) {
                    WorkflowAudit::record($document, 'Campus OPCR uploaded', null, $document->only('original_name', 'evaluation_cycle_id', 'workspace_office_id'));
                }
                return $document;
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }
        if (! $document->wasRecentlyCreated) {
            Storage::disk('local')->delete($path);
            return redirect()->route('target-documents.show', $document)->with('status', 'This file is already here. Continue from the first unassigned target.');
        }

        return redirect()->route('target-documents.show', $document);
    }

    public function show(Request $request, TargetDocument $document)
    {
        $this->authorizeDocument($request, $document);
        abort_if($document->isManual(), 404);

        return $this->reviewDocument($request, $document);
    }

    private function reviewDocument(Request $request, TargetDocument $document)
    {
        $document->setRelation('drafts', $document->drafts()->orderBy('id')->get());
        app(\App\Services\TargetWeightDistribution::class)->suggestFromGoals($document->drafts);

        $options = $this->assignmentOptions($request, $document);
        $options['recipientIssues'] = [];
        if (!$request->user()->is_demo && $document->status === 'review' && $document->evaluationCycle->planning_enabled) {
            // An appointment needs a headed office. Eligibility and AI access are checked separately.
            $eligible = $options['previewOnly'] ? [] : $options['assignmentPeople']->all();
            $options['assignmentPeople'] = $options['directory']->filter(fn ($person) =>
                $person->office?->is_active && $person->office->head_id && $person->office->head?->belongsToOffice($person->office_id));
            foreach ($options['assignmentPeople'] as $key => $person) {
                if (isset($eligible[$key]) || $options['director']?->id === $key) {
                    continue;
                }
                $options['recipientIssues'][$key] = match (true) {
                    !$person->office->hierarchy_verified_at => 'Verify the office hierarchy for IPCR assignment.',
                    !trim($person->planning_duties ?? '') => 'Record verified planning duties for this person.',
                    default => 'Check the IPCR reporting level and access under this OPCR.',
                };
            }
        }
        $check = $request->session()->get('assignment_check');
        $showCheck = ($check['document'] ?? null) === $document->id && $request->user()->canMonitorTargetConflicts();
        $scan = $showCheck && $check['scan'] ? TargetConflictScan::find($check['scan']) : null;
        return view($document->isManual() ? 'target-documents.carry-forward' : 'target-documents.show', ['document' => $document,
            'showCheck' => $showCheck, 'assignmentCheck' => $scan && app(TargetConflictReview::class)->canView($request->user(), $scan) ? $scan : null,
            'officeMatches' => $request->session()->get("office_matches.{$request->user()->id}.{$document->id}", []),
            'pendingAssignmentApproval' => $request->user()->hasAnyRole(['Administrator', 'Planning Officer'])
                && app(\App\Services\AssignmentApproval::class)->plansForDocument($document)->where('state', 'draft')->exists(),
            ...$options]);
    }

    public function suggestOffices(Request $request, TargetDocument $document, TargetDocumentAi $ai)
    {
        $this->authorizeDocument($request, $document);
        abort_unless(!$request->user()->is_demo && !$document->isManual() && $document->status === 'review'
            && $document->evaluationCycle->planning_enabled, 403);
        $drafts = $document->drafts()->whereNull('performance_target_id')->whereNull('office_target_id')->get()
            ->reject(fn ($draft) => ($draft->proposal['cd_only'] ?? false) || !empty($draft->proposal['suggested_offices']));
        $offices = $this->assignmentOptions($request, $document)['assignmentOffices'];
        if ($drafts->isEmpty() || $offices->isEmpty()) {
            return back()->withErrors(['office' => 'No unmatched targets or accessible offices are available.']);
        }
        try {
            $matches = $ai->suggestOffices($drafts, $offices);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['office' => $e->getMessage()]);
        }
        $request->session()->put("office_matches.{$request->user()->id}.{$document->id}", $matches);

        return redirect()->route('target-documents.show', $document)->with('status',
            count($matches).' office suggestions for this session. Review each allocation before assigning.');
    }

    private function assignmentOptions(Request $request, TargetDocument $document): array
    {
        $assignmentPlans = CommitmentPlan::where('evaluation_cycle_id', $document->evaluation_cycle_id)->where('level', 'opcr')
            ->when($document->workspace_office_id, fn ($q, $id) => $q->where('office_id', $id))
            ->whereNull('parent_id')->where(fn ($q) => $q->where('state', 'draft')->orWhere(fn ($published) => $published->where('state', 'approved')->whereIn('approval_method', CommitmentPlan::DOCUMENT_ASSIGNMENTS)))->with('office')->get()
            ->filter(fn ($plan) => $document->evaluationCycle->isOpen() && ($document->workspace_office_id || app(PlanningOrganization::class)->canPrepare($request->user(), $plan)));
        $assignmentPlan = $this->documentPlan($request, $document, $assignmentPlans);
        $actor = $request->user();
        $newRoot = null;
        $setupIssue = null;
        $cycle = $document->evaluationCycle;
        if (!$assignmentPlan && $assignmentPlans->isEmpty() && $cycle->planning_enabled && $cycle->isOpen() && !$cycle->usesUniversityOpcr()) {
            $org = app(PlanningOrganization::class);
            $roots = Office::whereIn('id', $org->rootOfficeIds($cycle))->whereIn('id', $org->ownedOfficeIds($actor))
                ->when($document->workspace_office_id, fn ($q, $id) => $q->whereKey($id))->get();
            if ($roots->count() === 1) {
                $candidate = $roots->first();
                try {
                    $org->verify($candidate);
                    $cycle->ensurePcrCreationOpen();
                    if (!$document->workspace_office_id && $candidate->planning_reviewer_id === $actor->id && !($actor->hasRole('Planning Officer') && $candidate->organization_scope === 'campus')) {
                        $setupIssue = 'The campus OPCR needs a reviewer other than the preparer.';
                    } elseif (!CommitmentPlan::where('evaluation_cycle_id', $cycle->id)->where('office_id', $candidate->id)->where('level', 'opcr')->exists()
                        && ($document->workspace_office_id || $org->isOwner($actor, $candidate))) {
                        $newRoot = $candidate;
                    }
                } catch (ValidationException $e) {
                    $setupIssue = collect($e->errors())->flatten()->first();
                }
            } elseif ($roots->isEmpty()) {
                $setupIssue = 'No campus OPCR office is configured for your access. An administrator must link the top office to the campus and verify its level, mandate, head and separate reviewer, then verify the receiving divisions and units.';
            }
        }
        $root = $assignmentPlan?->office ?? $newRoot;
        $assignment = app(\App\Services\DocumentTargetAssignment::class);
        $director = $root ? $assignment->director($actor, $root) : null;
        $scope = $document->workspaceOffice ? $this->workspace->officeIds($document->workspaceOffice) : null;
        $directory = $assignment->directory($actor);
        if ($scope) {
            $directory = $directory->whereIn('office_id', $scope);
        } else {
            $organization = app(PlanningOrganization::class);
            $directory = $directory->whereIn('office_id', $organization->ownedOfficeIds($actor));
            if ($root) {
                $directory = $directory->filter(fn ($person) => $person->office
                    && $person->office->organization_scope === $root->organization_scope
                    && $person->office->campus_id === $root->campus_id && $person->office->campus === $root->campus
                    && in_array($root->id, $organization->ancestors($person->office), true));
            }
        }
        $assignmentPeople = $assignment->recipients($actor, $directory, $scope);
        $assignmentOffices = $root ? $assignment->offices($actor, $root, $scope) : collect();
        if ($root) {
            $assignmentPeople = $assignmentPeople->whereIn('office_id', $actor->is_demo
                ? $assignmentPeople->filter(fn ($person) => in_array($root->id, app(PlanningOrganization::class)->ancestors($person->office), true))->pluck('office_id')
                : $assignmentOffices->pluck('id'));
        }
        $previewOnly = !$root || (!$director && $assignmentPeople->isEmpty() && $assignmentOffices->isEmpty());
        if (!$root && !$scope && $previewOnly && !$actor->is_demo && $document->evaluationCycle->planning_enabled) {
            $assignmentOffices = Office::forCampus()->whereIn('id', app(PlanningOrganization::class)->ownedOfficeIds($actor))
                ->with(['head.roles', 'head.secondaryOfficeAppointment.role'])->whereNotNull('head_id')
                ->orderBy('name')->get()->filter(fn ($office) => $office->assignmentReportType())->values();
        }

        return compact('assignmentPlans', 'assignmentPlan', 'assignmentPeople', 'assignmentOffices', 'previewOnly', 'newRoot', 'setupIssue', 'director', 'directory');
    }

    public function approveAssignments(Request $request, TargetDocument $document, \App\Services\AssignmentApproval $approval)
    {
        $this->authorizeDocument($request, $document);
        $request->validate(['confirmed' => ['accepted']]);
        $approval->publishDocument($document, $request->user());

        return back()->with('status', 'Previously assigned commitments are now Planning Officer-approved. Employees can accept their targets and upload accomplishments with MOV.');
    }

    private function documentPlan(Request $request, TargetDocument $document, \Illuminate\Support\Collection $plans): ?CommitmentPlan
    {
        if ($plans->count() === 1) {
            return $plans->first();
        }
        if ($request->user()->office) {
            try {
                $root = app(PlanningOrganization::class)->rootForOffice($document->evaluationCycle, $request->user()->office);
                return $plans->firstWhere('office_id', $root->id);
            } catch (\Illuminate\Validation\ValidationException $exception) {
                return null;
            }
        }
        return null;
    }

    public function assignInline(Request $request, TargetDocumentDraft $draft, \App\Services\DocumentTargetAssignment $assignment)
    {
        $this->authorizeDocument($request, $draft->document);
        abort_unless($draft->document->evaluationCycle->planning_enabled, 422);
        $byOffice = in_array($request->input('recipient_type'), ['opcr', 'dpcr', 'upcr', 'office'], true);
        $field = $byOffice ? 'office_shares' : 'person_shares';
        $data = $request->validate(CommitmentPlanningController::targetRules() + [
            'proposal_version' => ['sometimes', 'string', 'max:64'],
            'plan_id' => ['nullable', 'integer', Rule::exists('commitment_plans', 'id')],
            'recipient_type' => ['sometimes', Rule::in(['opcr', 'dpcr', 'upcr', 'ipcr', 'office', 'individual'])],
            ($byOffice ? 'person_shares' : 'office_shares') => ['prohibited'],
            $field => ['required', 'array', 'min:1', 'max:100'],
            $field.'.*' => ['nullable', 'numeric', 'gt:0', 'max:9999999999.99', 'decimal:0,2'],
            'confirmed' => ['accepted'],
            'review_hierarchy' => ['sometimes', 'array:category,category_weight,goal_title,goal_weight,objective'],
            'review_hierarchy.category' => ['nullable', 'string', 'max:1000'],
            'review_hierarchy.goal_title' => ['nullable', 'string', 'max:1000'],
            'review_hierarchy.objective' => ['nullable', 'string', 'max:1000'],
            'review_hierarchy.category_weight' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'review_hierarchy.goal_weight' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'review_program' => ['nullable', 'string', 'max:5000'],
            'review_program_outcome' => ['nullable', 'string', 'max:5000'],
        ]);
        $assigned = DB::transaction(function () use ($request, $draft, $assignment, $data, $field, $byOffice) {
            $cycle = EvaluationCycle::lockForUpdate()->findOrFail($draft->document->evaluation_cycle_id);
            $document = TargetDocument::lockForUpdate()->findOrFail($draft->target_document_id);
            $document->setRelation('evaluationCycle', $cycle);
            $this->authorizeDocument($request, $document);
            $current = $document->drafts()->lockForUpdate()->findOrFail($draft->id);
            if ($current->performance_target_id || $current->office_target_id) {
                return false;
            }
            if ($document->status !== 'review') {
                throw ValidationException::withMessages(['assignment' => 'Wait for document analysis to finish, then refresh the page.']);
            }
            if ($document->workspace_office_id) {
                $cycle->ensurePcrCreationOpen();
                if ($request->filled('proposal_version') && !hash_equals($current->proposalVersion(), (string) $request->input('proposal_version'))) {
                    return 'changed';
                }
            }
            if (isset($data['plan_id'])) {
                $plan = CommitmentPlan::findOrFail($data['plan_id']);
            } else {
                $draft->document->setRelation('evaluationCycle', $cycle);
                $options = $this->assignmentOptions($request, $draft->document);
                if ($options['previewOnly']) {
                    throw ValidationException::withMessages(['setup' => $options['setupIssue'] ?? 'Verify the campus OPCR and recipients before assigning.']);
                }
                $plan = $options['assignmentPlan'] ?? app(CommitmentPlanning::class)->createPlan($request->user(), $cycle, $options['newRoot'], 'opcr', null,
                    documentAssignment: true, cascade: \App\Services\DocumentCascade::forDocument($document, $request->user()));
            }
            $shares = $data[$field];
            $level = $byOffice ? $data['recipient_type'] : 'ipcr';
            unset($data['plan_id'], $data['office_shares'], $data['person_shares'], $data['confirmed'], $data['recipient_type'], $data['proposal_version']);
            try {
                return $assignment->assign($current->setRelation('document', $document), $plan, $request->user(), $data, $shares, $level);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                if ($exception->getStatusCode() !== 422) {
                    throw $exception;
                }
                throw ValidationException::withMessages(['assignment' => $exception->getMessage() ?: 'Check the selected office, parent plan and evaluation period.']);
            }
        });
        if ($assigned === 'changed') {
            return redirect(route('target-documents.show', $draft->document).'#assign-target-'.$draft->id)
                ->with('status', 'This suggestion changed while you were reviewing it. Review the latest details before assigning.');
        }
        if ($assigned && config('spms.target_assistance.enabled')) {
            // The assignment is committed. A failed advisory scan must never prompt a second assignment.
            try {
                $scan = app(TargetConflictReview::class)->scan($assigned->plan, $request->user(), ai: true, publish: true);
                $request->session()->flash('assignment_check', ['document' => $draft->target_document_id, 'scan' => $scan->id]);
            } catch (\Throwable $exception) {
                report($exception);
                $request->session()->flash('assignment_check', ['document' => $draft->target_document_id, 'scan' => null]);
            }
        }
        if (isset($draft->proposal['carry_forward'])) {
            return redirect()->route('planning.index')->with('status', $assigned ? 'Remaining work assigned. The previous period is unchanged.' : 'This work was already assigned.');
        }
        $next = $draft->document->drafts()->whereNull('performance_target_id')->whereNull('office_target_id')->orderBy('id')->value('id');

        $redirect = redirect(route('target-documents.show', $draft->document).($next ? '#assign-target-'.$next : '#assignment-complete'));
        if (!$assigned) {
            return $redirect->with('status', 'This target was already assigned. No changes were made. '.($next ? 'Continue with the next target.' : 'All targets are complete.'));
        }

        return $redirect->with('status', $byOffice ? 'Office target assigned and approved. No individual IPCR was created.' : ($next ? 'Target assigned and approved. The employee accepts it before reporting work. Continue with the next target.' : 'Targets assigned and approved. Employees can accept, report actual accomplishments and upload MOV. Final performance review remains separate.'));
    }

    public function destroy(Request $request, TargetDocument $document)
    {
        $this->authorizeDocument($request, $document);
        abort_unless($document->created_by === $request->user()->id || $request->user()->hasRole('Administrator'), 403);
        abort_if($document->isManual(), 404);
        DB::transaction(function () use ($document) {
            $locked = TargetDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
            if ($locked->workspace_office_id && $locked->drafts()->whereNotNull('performance_target_id')->exists()) {
                throw ValidationException::withMessages(['document' => 'Keep the shared OPCR as the source for assigned targets.']);
            }
            if ($locked->status === 'analyzing' && $locked->updated_at->gt(now()->subMinutes(10))) {
                throw ValidationException::withMessages(['document' => 'Wait for document analysis to finish before deleting this file.']);
            }
            abort_if(TargetScopeDraft::whereIn('document_draft_id', $locked->drafts()->pluck('id'))->exists(), 422, 'This document is referenced by a private or confirmed OPCR scope draft. Preserve its source record.');
            if (Storage::disk('local')->exists($locked->path) && ! Storage::disk('local')->delete($locked->path)) {
                throw ValidationException::withMessages(['document' => 'The file could not be deleted. Please try again.']);
            }
            WorkflowAudit::record($locked, 'Source document deleted', ['original_name' => $locked->original_name], null);
            // Drafts cascade on deletion; previously assigned targets remain intact.
            $locked->delete();
        });

        return redirect()->route('target-documents.index')->with('status', 'Document deleted. Previously assigned targets have been kept.');
    }

    public function download(Request $request, TargetDocument $document)
    {
        $this->authorizeDocument($request, $document);
        abort_if($document->isManual(), 404);

        return Storage::disk('local')->download($document->path, $document->original_name);
    }

    public function analyze(Request $request, TargetDocument $document, TargetDocumentAi $ai)
    {
        $this->authorizeDocument($request, $document);
        abort_if($document->isManual(), 404);
        $token = (string) Str::uuid();
        $claimed = TargetDocument::whereKey($document->id)->where(function ($query) {
            $query->whereIn('status', ['uploaded', 'failed'])->orWhere(function ($stale) {
                $stale->where('status', 'analyzing')->where('updated_at', '<', now()->subMinutes(10));
            });
        })->update(['status' => 'analyzing', 'analysis_token' => $token, 'error' => null, 'updated_at' => now()]);
        if (! $claimed) {
            return back()->withErrors(['analysis' => 'This document is already being analyzed or has results ready for review.']);
        }
        set_time_limit(420);
        try {
            $result = $ai->analyze($document);
            DB::transaction(function () use ($document, $result, $token) {
                $document = TargetDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
                if ($document->status !== 'analyzing' || $document->analysis_token !== $token) {
                    return;
                }
                foreach ($result['targets'] as $proposal) {
                    $document->drafts()->create(['proposal' => $proposal]);
                }
                WorkflowAudit::record($document, 'AI document analysis generated', null, $result);
                $document->update(['status' => 'review', 'analysis_token' => null, 'summary' => $result['summary']."\n\n".($result['warnings'] ?? ''), 'error' => null]);
            });
        } catch (\RuntimeException $exception) {
            TargetDocument::whereKey($document->id)->where('analysis_token', $token)
                ->update(['status' => 'failed', 'analysis_token' => null, 'error' => $exception->getMessage()]);
        }

        return redirect()->route('target-documents.show', $document);
    }

    public function repairHierarchy(Request $request, TargetDocument $document, TargetDocumentAi $ai)
    {
        $this->authorizeDocument($request, $document);
        abort_if($document->isManual(), 404);
        $token = (string) Str::uuid();
        $claimed = TargetDocument::whereKey($document->id)->where('status', 'review')
            ->update(['status' => 'analyzing', 'analysis_token' => $token, 'error' => null, 'updated_at' => now()]);
        if (! $claimed) {
            return back()->withErrors(['analysis' => 'Wait for analysis to finish before re-reading the hierarchy.']);
        }
        set_time_limit(300);
        try {
            $drafts = $document->drafts()->orderBy('id')->get();
            $result = $ai->hierarchy($document, $drafts->pluck('proposal')->all());
            DB::transaction(function () use ($document, $drafts, $result, $token) {
                $locked = TargetDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
                if ($locked->analysis_token !== $token || $locked->status !== 'analyzing') {
                    return;
                }
                $before = [];
                $after = [];
                foreach ($result['mappings'] as $mapping) {
                    $draft = TargetDocumentDraft::whereKey($drafts[$mapping['target_index']]->id)->lockForUpdate()->firstOrFail();
                    if ($locked->workspace_office_id && ($draft->performance_target_id || $draft->office_target_id)) continue;
                    $before[$draft->id] = $draft->proposal;
                    $changes = \Illuminate\Support\Arr::only($mapping, ['program', 'program_outcome', 'goal_hierarchy']);
                    if ($draft->proposal['goal_category_reviewed'] ?? false) {
                        $changes['goal_hierarchy'] = [
                            ...($changes['goal_hierarchy'] ?? $draft->proposal['goal_hierarchy']),
                            ...\Illuminate\Support\Arr::only($draft->proposal['goal_hierarchy'], ['category', 'category_weight']),
                        ];
                    }
                    $draft->update(['proposal' => [...$draft->proposal, ...$changes]]);
                    $after[$draft->id] = $draft->proposal;
                }
                WorkflowAudit::record($locked, 'Source program and outcome hierarchy re-read', $before, ['drafts' => $after, 'warnings' => $result['warnings']]);
                $locked->update(['status' => 'review', 'analysis_token' => null, 'error' => $result['warnings'] ?: null]);
            });
        } catch (\RuntimeException $exception) {
            TargetDocument::whereKey($document->id)->where('analysis_token', $token)
                ->update(['status' => 'review', 'analysis_token' => null, 'error' => $exception->getMessage()]);
        }

        return redirect()->route('target-documents.show', $document)->with('status', 'Program/outcome re-read finished. Check the grouping and any source-reading notes below.');
    }

    public function updateGoal(Request $request, TargetDocument $document)
    {
        $this->authorizeDocument($request, $document);
        abort_if($document->isManual(), 404);
        $data = $request->validate([
            'goal_group' => ['required', 'integer', 'min:1'],
            'goal_category' => ['required', 'string', 'max:1000'],
            'goal_category_weight' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
        ]);

        DB::transaction(function () use ($document, $data) {
            $source = TargetDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
            abort_unless($source->status === 'review', 422, 'Wait for document analysis to finish.');
            $allDrafts = $source->drafts()->orderBy('id')->lockForUpdate()->get();
            $anchor = $allDrafts->find($data['goal_group']);
            if (! $anchor) {
                throw ValidationException::withMessages(['goal_group' => 'Choose a goal from this document.']);
            }
            $heading = $anchor->goalGroupHeading();
            $drafts = $allDrafts->filter(fn ($draft) => $draft->goalGroupHeading() === $heading);
            $hasLinkedTargets = $drafts->contains(fn ($draft) => $draft->office_target_id || $draft->performance_target_id);
            if ($source->workspace_office_id && $hasLinkedTargets) {
                throw ValidationException::withMessages(['goal_group' => 'Assigned goals must be changed through an amendment.']);
            }
            $currentWeight = $anchor->proposal['goal_hierarchy']['category_weight'] ?? null;
            $currentWeight = $currentWeight === null ? null : (float) $currentWeight;
            $requestedWeight = isset($data['goal_category_weight']) ? (float) $data['goal_category_weight'] : null;
            if ($hasLinkedTargets && ! array_key_exists('goal_category_weight', $data)) {
                $requestedWeight = $currentWeight;
            }
            if ($hasLinkedTargets && $requestedWeight !== $currentWeight) {
                throw ValidationException::withMessages(['goal_category_weight' => 'Goal weight cannot change after a target is assigned or imported.']);
            }
            $newHeading = TargetDocumentDraft::goalHeading($data['goal_category'], $requestedWeight);
            if ($allDrafts->contains(fn ($draft) => $draft->goalGroupHeading() !== $heading
                && mb_strtolower($draft->goalGroupHeading()) === mb_strtolower($newHeading))) {
                throw ValidationException::withMessages(['goal_category' => 'Another goal already has this name and weight.']);
            }

            $before = [];
            $after = [];
            foreach ($drafts as $draft) {
                $proposal = $draft->proposal;
                $before[$draft->id] = $proposal['goal_hierarchy'] ?? null;
                $proposal['goal_hierarchy'] = [
                    ...($proposal['goal_hierarchy'] ?? []),
                    'category' => $data['goal_category'],
                    'category_weight' => $requestedWeight,
                ];
                $proposal['goal_category_reviewed'] = true;
                $draft->update(['proposal' => $proposal]);
                $after[$draft->id] = $proposal['goal_hierarchy'];
            }
            WorkflowAudit::record($source, 'Goal category corrected during document review', $before, $after);
        });

        return redirect()->route('target-documents.show', $document)->with('status', 'Goal name and weight updated.');
    }

    public function divideWeights(Request $request, TargetDocument $document, TargetDocumentAi $ai)
    {
        $this->authorizeDocument($request, $document);
        abort_if($document->isManual(), 404);
        $token = (string) Str::uuid();
        $claimed = TargetDocument::whereKey($document->id)->where('status', 'review')
            ->update(['status' => 'analyzing', 'analysis_token' => $token, 'updated_at' => now()]);
        if (! $claimed) return back()->withErrors(['weights' => 'Wait for document analysis to finish.']);
        set_time_limit(300);
        try {
            $drafts = $document->drafts()->orderBy('id')->get();
            if ($drafts->contains(fn ($d) => $d->office_target_id || $d->performance_target_id)) {
                throw new \RuntimeException('Divide weights before assigning or importing targets. Existing assignments are kept; approved weights cannot be redistributed here.');
            }
            $proposals = $ai->weights($document, $drafts->pluck('proposal')->all());
            DB::transaction(function () use ($document, $drafts, $proposals, $token) {
                $locked = TargetDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
                if ($locked->analysis_token !== $token || $locked->status !== 'analyzing') return;
                foreach ($drafts as $index => $draft) {
                    $current = TargetDocumentDraft::whereKey($draft->id)->lockForUpdate()->firstOrFail();
                    if ($current->office_target_id || $current->performance_target_id) throw new \RuntimeException('An assignment was created during analysis. No weights were changed.');
                    $current->update(['proposal' => $proposals[$index]]);
                }
                WorkflowAudit::record($locked, 'AI target weights divided for review', $drafts->pluck('proposal')->all(), $proposals);
                $locked->update(['status' => 'review', 'analysis_token' => null, 'error' => null]);
            });
        } catch (\RuntimeException $exception) {
            TargetDocument::whereKey($document->id)->where('analysis_token', $token)->update(['status' => 'review', 'analysis_token' => null, 'error' => $exception->getMessage()]);
        }
        return redirect()->route('target-documents.show', $document)->with('status', 'Weight review finished. Check totals, source conflicts and each target before assignment.');
    }

    public function review(Request $request, TargetDocumentDraft $draft, GuidedTargetPlanning $guided)
    {
        $this->authorizeDocument($request, $draft->document);
        if ($draft->document->workspace_office_id) {
            return redirect(route('target-documents.show', $draft->document).'#assign-target-'.$draft->id);
        }
        if (! $draft->document->isManual()) {
            $document = $draft->document;
            $drafts = $document->drafts()->orderBy('id')->get();
            app(\App\Services\TargetWeightDistribution::class)->suggestFromGoals($drafts);
            $draft = $drafts->find($draft->id) ?? $draft;
            $draft->setRelation('document', $document->setRelation('drafts', $drafts));
        }
        $cycle = $draft->document->evaluationCycle;
        if ($cycle->planning_enabled && $draft->document->isManual() && isset($draft->proposal['carry_forward'])) {
            return $this->reviewDocument($request, $draft->document);
        }
        if ($cycle->planning_enabled) {
            $plans = CommitmentPlan::where('evaluation_cycle_id', $cycle->id)->where('level', 'opcr')
                ->whereNull('parent_id')->where('state', 'draft')->with('office')->get()
                ->filter(fn ($plan) => app(PlanningOrganization::class)->canPrepare($request->user(), $plan));
            $plan = $request->filled('plan') ? $plans->find($request->integer('plan')) : ($plans->count() === 1 ? $plans->first() : null);
            abort_if($request->filled('plan') && ! $plan && $cycle->isOpen() && ! $draft->performance_target_id, 404);
            $scope = $plan && $cycle->isOpen() && ! $draft->performance_target_id
                ? $guided->reviewContext($plan)
                : null;

            $scopeDraft = $scope ? TargetScopeDraft::where('document_draft_id', $draft->id)
                ->where('commitment_plan_id', $plan->id)->where('plan_revision', $plan->revision)
                ->where('created_by', $request->user()->id)->whereNull('performance_target_id')->latest('id')->first() : null;

            return view('planning.import', [
                'draft' => $draft, 'plans' => $plans, 'scope' => $scope, 'scopeDraft' => $scopeDraft,
                'approvedPlans' => CommitmentPlan::where('evaluation_cycle_id', $cycle->id)->where('level', 'opcr')
                    ->whereNull('parent_id')->where('state', 'approved')->with('office')->get()
                    ->filter(fn ($existing) => app(PlanningOrganization::class)->canPrepare($request->user(), $existing)),
                'preview' => $scopeDraft ? $guided->normalize($plan, $scopeDraft->payload) : null,
            ]);
        }

        return view('target-documents.review', [
            'draft' => $draft,
            'offices' => Office::where('is_active', true)->where('campus', config('hinunangan.campus_id'))->with(['targetHeads', 'employees.roles'])->orderBy('name')->get(),
        ]);
    }

    public function assign(Request $request, TargetDocumentDraft $draft, TargetDocumentAi $ai)
    {
        $this->authorizeDocument($request, $draft->document);
        CommitmentPlanning::legacyOnly($draft->document->evaluationCycle);
        if ($draft->office_target_id) {
            return redirect()->route('office-targets.show', $draft->office_target_id);
        }
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'success_indicator' => ['required', 'string', 'max:5000'],
            'target_value' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99', 'decimal:0,2'],
            'unit_of_measure' => ['required', 'string', 'max:100'],
            'weight' => ['required', 'numeric', 'min:0.01', 'max:100'],
            'priority' => ['required', Rule::in(OfficeTarget::PRIORITIES)],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'office_ids' => ['required', 'array', 'min:1', 'max:20'],
            'office_ids.*' => ['integer', 'distinct', Rule::exists('offices', 'id')->where('is_active', true)->where('campus', config('hinunangan.campus_id'))],
            'allocations' => ['required', 'array', 'max:20'],
            'allocations.*' => ['nullable', 'numeric', 'min:0.01', 'max:9999999999.99', 'decimal:0,2'],
            'assignment_type' => ['sometimes', Rule::in(['office', 'individual'])],
            'employee_allocations' => ['sometimes', 'array', 'max:200'],
            'employee_allocations.*' => ['nullable', 'numeric', 'min:0.01', 'max:9999999999.99', 'decimal:0,2'],
            'confirmed' => ['accepted'],
        ]);
        $allocations = [];
        foreach ($data['office_ids'] as $officeId) {
            if (empty($data['allocations'][$officeId])) {
                throw ValidationException::withMessages(['allocations' => 'Enter a positive allocation for every selected office.']);
            }
            $allocations[(int) $officeId] = $data['allocations'][$officeId];
        }
        $allocated = array_sum(array_map(fn ($value) => (int) round($value * 100), $allocations));
        if ($allocated !== (int) round($data['target_value'] * 100)) {
            throw ValidationException::withMessages(['allocations' => 'Office allocations must equal the total target value.']);
        }
        $employeeAllocations = [];
        if (($data['assignment_type'] ?? 'office') === 'individual') {
            $requested = collect($data['employee_allocations'] ?? [])->filter(fn ($v) => $v !== null);
            $people = User::whereIn('id', $requested->keys())->whereIn('office_id', array_keys($allocations))->get();
            if ($requested->isEmpty() || $people->count() !== $requested->count()) {
                throw ValidationException::withMessages(['employee_allocations' => 'Select registered individuals belonging to the selected offices.']);
            }
            foreach ($allocations as $officeId => $quantity) {
                $total = $people->where('office_id', $officeId)->sum(fn ($person) => (int) round($requested[$person->id] * 100));
                if ($total !== (int) round($quantity * 100)) {
                    throw ValidationException::withMessages(['employee_allocations' => 'Individual quantities must equal the allocation for each selected office.']);
                }
            }
            foreach ($people as $person) {
                $employeeAllocations[$person->id] = ['allocated_target_value' => $requested[$person->id], 'assigned_by' => $request->user()->id];
            }
        }
        unset($data['office_ids'], $data['allocations'], $data['confirmed'], $data['assignment_type'], $data['employee_allocations']);
        if (! EvaluationCycle::whereKey($draft->document->evaluation_cycle_id)->where('status', EvaluationCycle::STATUS_OPEN)->exists()) {
            throw ValidationException::withMessages(['period' => 'The evaluation period is closed. Ask the administrator to reopen it before assignment.']);
        }
        $data['start_date'] = $draft->document->evaluationCycle->periodStart()->toDateString();
        $data['deadline'] = $draft->document->evaluationCycle->periodEnd()->toDateString();
        $draft->document->evaluationCycle->validateSchedule($data);
        $briefings = [];
        if (! $draft->document->isManual()) {
            set_time_limit(180);
            try {
                $briefings = $ai->briefings($data, $allocations);
            } catch (\RuntimeException $exception) {
                return back()->withInput()->withErrors(['analysis' => $exception->getMessage()]);
            }
        }
        $targetId = DB::transaction(function () use ($request, $draft, $data, $allocations, $briefings, $employeeAllocations) {
            $source = TargetDocument::whereKey($draft->target_document_id)->lockForUpdate()->firstOrFail();
            abort_unless($source->status === 'review', 422, 'Wait for document analysis to finish.');
            $locked = TargetDocumentDraft::whereKey($draft->id)->lockForUpdate()->firstOrFail();
            if ($locked->office_target_id) {
                return $locked->office_target_id;
            }
            if (isset($locked->proposal['weight_budget']) && abs($data['weight'] - $locked->proposal['weight']) > 0.0001) {
                throw ValidationException::withMessages(['weight' => 'Use the distributed weight so the document budgets remain balanced. Re-run AI division before assignments to revise the distribution.']);
            }
            $cycle = EvaluationCycle::whereKey($draft->document->evaluation_cycle_id)->lockForUpdate()->firstOrFail();
            if ($cycle->status !== EvaluationCycle::STATUS_OPEN) {
                throw ValidationException::withMessages(['period' => 'The evaluation period has closed.']);
            }
            CommitmentPlanning::legacyOnly($cycle);
            $data['start_date'] = $cycle->periodStart()->toDateString();
            $data['deadline'] = $cycle->periodEnd()->toDateString();
            $cycle->validateSchedule($data);
            $target = OfficeTarget::create([
                ...$data, 'created_by' => $request->user()->id, 'evaluation_cycle_id' => $cycle->id,
                'description' => $draft->proposal['source_excerpt'],
            ]);
            $pivots = [];
            foreach ($allocations as $officeId => $allocation) {
                $pivots[$officeId] = ['allocated_target_value' => $allocation, 'ai_briefing' => isset($briefings[$officeId]) ? json_encode($briefings[$officeId], JSON_THROW_ON_ERROR) : null];
            }
            $target->offices()->sync($pivots);
            app(TargetHierarchy::class)->linkAvailableUpcrs($target);
            $target->assignedEmployees()->sync($employeeAllocations);
            foreach ($target->assignedEmployees as $person) {
                $person->notify(new EmployeeTargetAssignedNotification($target, $request->user()->name));
            }
            $locked->update(['office_target_id' => $target->id]);
            WorkflowAudit::record($target, 'Source proposal reviewed and target assignments confirmed', [$source->isManual() ? 'manual_entry' : 'ai_proposal' => $locked->proposal], ['target' => $target->toArray(), 'allocations' => $allocations, 'allocation_percentages' => collect($allocations)->map(fn ($quantity) => round($quantity / $target->target_value * 100, 2))->all(), 'briefings' => $briefings, ...($source->isManual() ? ['manual_draft_id' => $locked->id] : ['source_document_id' => $source->id])]);
            $target->notifyAssignedSupervisors(array_keys($allocations));

            return $target->id;
        });

        return redirect()->route('office-targets.show', $targetId)->with('status', 'Target assigned. Office heads have been notified.');
    }

    private function authorizeDocument(Request $request, TargetDocument $document): void
    {
        $this->workspace->authorize($request->user(), $document);
        if ($document->workspace_office_id && !$request->isMethodSafe()) {
            $document->evaluationCycle->ensurePcrCreationOpen();
        }
    }
}
