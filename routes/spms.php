<?php

use App\Http\Controllers\AccomplishmentController;
use App\Http\Controllers\CommitmentPlanningController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DpcrController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\EvaluationController;
use App\Http\Controllers\EvaluationCycleController;
use App\Http\Controllers\EvidenceAnalysisController;
use App\Http\Controllers\GuidedTargetController;
use App\Http\Controllers\HistoricalPcrController;
use App\Http\Controllers\HrHeadRatingController;
use App\Http\Controllers\IpcrController;
use App\Http\Controllers\MovController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OfficeController;
use App\Http\Controllers\OfficeTargetController;
use App\Http\Controllers\OpcrController;
use App\Http\Controllers\PerformanceTargetController;
use App\Http\Controllers\PlanningCampusController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportAttachmentController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReportWorkflowController;
use App\Http\Controllers\StrategicGoalController;
use App\Http\Controllers\StrategicObjectiveController;
use App\Http\Controllers\TargetDocumentController;
use App\Http\Controllers\TargetMovController;
use App\Http\Controllers\UpcrController;
use Illuminate\Support\Facades\Route;

Route::pattern('office_target', '[0-9]+');

Route::post('/office-appointment', [\App\Http\Controllers\OfficeAppointmentController::class, 'update'])
    ->middleware('auth')->name('office-appointment.update');

Route::get('/dashboard', DashboardController::class)
    ->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware(['auth', \App\Http\Middleware\TargetAssistanceWorkflow::class])->group(function () {
    Route::post('target-assistance/preview', [\App\Http\Controllers\TargetAssistanceController::class, 'preview'])->middleware('throttle:10,1')->name('target-assistance.preview');
    Route::get('target-conflicts', [\App\Http\Controllers\TargetConflictController::class, 'index'])->name('target-conflicts.index');
    Route::post('target-conflicts/scans', [\App\Http\Controllers\TargetConflictController::class, 'scan'])->middleware('throttle:5,1')->name('target-conflicts.scan');
    Route::get('target-conflicts/scans/{scan}', [\App\Http\Controllers\TargetConflictController::class, 'show'])->name('target-conflicts.show');
    Route::get('target-conflicts/scans/{scan}/assignment-status', [\App\Http\Controllers\TargetConflictController::class, 'assignmentStatus'])->name('target-conflicts.assignment-status');
    Route::post('target-conflicts/scans/{scan}/dispositions', [\App\Http\Controllers\TargetConflictController::class, 'disposition'])->name('target-conflicts.disposition');
    Route::get('planning-campuses', [PlanningCampusController::class, 'index'])->name('planning.campuses');
    Route::post('planning-campuses', [PlanningCampusController::class, 'campus'])->name('planning.campus-store');
    Route::post('planning-campuses/offices', [PlanningCampusController::class, 'office'])->name('planning.campus-office');
    Route::post('planning-campuses/offices/{office}', [PlanningCampusController::class, 'classify'])->name('planning.campus-classify');
    Route::post('planning-campuses/grants', [PlanningCampusController::class, 'grant'])->name('planning.grant');
    Route::delete('planning-campuses/grants/{grant}', [PlanningCampusController::class, 'revoke'])->name('planning.grant-revoke');
    Route::post('planning-campuses/activate/{cycle}', [PlanningCampusController::class, 'activate'])->name('planning.campus-activate');
    Route::get('planning/{plan}/scope/new', [GuidedTargetController::class, 'create'])->name('planning.scope-create');
    Route::post('planning/{plan}/scope', [GuidedTargetController::class, 'store'])->name('planning.scope-store');
    Route::get('planning-scope-drafts/{scopeDraft}', [GuidedTargetController::class, 'show'])->name('planning.scope-show');
    Route::post('planning-scope-drafts/{scopeDraft}/confirm', [GuidedTargetController::class, 'confirm'])->name('planning.scope-confirm');
    Route::post('planning-scope-drafts/{scopeDraft}/suggest', [GuidedTargetController::class, 'suggest'])->middleware('throttle:10,1')->name('planning.scope-suggest');
    Route::get('archived-reports/{archive}/{format?}', \App\Http\Controllers\ArchivedReportController::class)
        ->whereNumber('archive')->where('format', 'pdf')->name('archived-reports.show');
    Route::get('historical-pcrs', [HistoricalPcrController::class, 'index'])->name('historical-pcrs.index');
    Route::get('historical-pcrs/create', [HistoricalPcrController::class, 'create'])->name('historical-pcrs.create');
    Route::post('historical-pcrs', [HistoricalPcrController::class, 'store'])->middleware('throttle:5,1')->name('historical-pcrs.store');
    Route::get('historical-pcrs/{historicalPcr}', [HistoricalPcrController::class, 'show'])->name('historical-pcrs.show');
    Route::get('historical-pcrs/{historicalPcr}/edit', [HistoricalPcrController::class, 'edit'])->name('historical-pcrs.edit');
    Route::put('historical-pcrs/{historicalPcr}', [HistoricalPcrController::class, 'update'])->name('historical-pcrs.update');
    Route::post('historical-pcrs/{historicalPcr}/verify', [HistoricalPcrController::class, 'verify'])->name('historical-pcrs.verify');
    Route::post('historical-pcrs/{historicalPcr}/corrections', [HistoricalPcrController::class, 'correction'])->name('historical-pcrs.correction');
    Route::get('historical-pcrs/{historicalPcr}/original', [HistoricalPcrController::class, 'original'])->name('historical-pcrs.original');
    Route::get('historical-pcrs/{historicalPcr}/pages/{page}', [HistoricalPcrController::class, 'page'])->whereNumber('page')->name('historical-pcrs.page');
    Route::get('historical-pcrs/{historicalPcr}/export/{format}', [HistoricalPcrController::class, 'export'])->where('format', 'docx|xlsx|pdf')->name('historical-pcrs.export');
    Route::post('evidence/{type}/{id}/analyze', [EvidenceAnalysisController::class, 'analyze'])->middleware('throttle:5,1')->name('evidence.analyze');
    Route::get('evidence/{type}/{id}/status', [EvidenceAnalysisController::class, 'status'])->name('evidence.status');
    Route::put('evidence/{type}/{id}/statement', [EvidenceAnalysisController::class, 'update'])->name('evidence.statement');
    Route::post('evidence/{type}/{id}/answers', [EvidenceAnalysisController::class, 'answers'])->middleware('throttle:10,1')->name('evidence.answers');

    Route::get('planning', [CommitmentPlanningController::class, 'index'])->name('planning.index');
    Route::get('planning/advanced-settings', [CommitmentPlanningController::class, 'advancedSettings'])->name('planning.advanced-settings');
    Route::post('movs/questions', [MovController::class, 'questions'])->middleware('throttle:10,1')->name('movs.questions');
    Route::get('office-target-proposals', [\App\Http\Controllers\OfficeTargetProposalController::class, 'index'])->name('office-target-proposals.index');
    Route::get('office-target-proposals/create', [\App\Http\Controllers\OfficeTargetProposalController::class, 'create'])->name('office-target-proposals.create');
    Route::post('office-target-proposals', [\App\Http\Controllers\OfficeTargetProposalController::class, 'store'])->name('office-target-proposals.store');
    Route::post('office-target-proposals/{proposal}/review', [\App\Http\Controllers\OfficeTargetProposalController::class, 'review'])->name('office-target-proposals.review');
    Route::post('planning', [CommitmentPlanningController::class, 'store'])->name('planning.store');
    Route::post('planning/organization/{office}', [CommitmentPlanningController::class, 'organization'])->name('planning.organization');
    Route::post('planning/duties/{person}', [CommitmentPlanningController::class, 'duties'])->name('planning.duties');
    Route::post('planning/activate/{cycle}', [CommitmentPlanningController::class, 'activate'])->name('planning.activate');
    Route::post('planning/proposals', [CommitmentPlanningController::class, 'proposal'])->name('planning.proposal');
    Route::post('planning/proposals/{proposal}/review', [CommitmentPlanningController::class, 'reviewProposal'])->name('planning.proposal-review');
    Route::post('planning/proposals/{proposal}/resubmit', [CommitmentPlanningController::class, 'resubmitProposal'])->name('planning.proposal-resubmit');
    Route::post('planning/targets/{target}/rate', [CommitmentPlanningController::class, 'rate'])->name('planning.rate');
    Route::post('planning/{plan}/rating-suggestions', [CommitmentPlanningController::class, 'ratingSuggestions'])->middleware('throttle:30,1')->name('planning.rating-suggestions');
    Route::get('planning/{plan}/approval/{event}/download', [CommitmentPlanningController::class, 'approvalEvidence'])->name('planning.approval-download');
    Route::post('planning/targets/{target}/update', [CommitmentPlanningController::class, 'updateTarget'])->name('planning.target-update');
    Route::post('planning/targets/{target}/eligibility', [CommitmentPlanningController::class, 'eligibility'])->name('planning.eligibility');
    Route::post('planning/targets/{target}/driver', [CommitmentPlanningController::class, 'driver'])->name('planning.driver');
    Route::post('planning/targets/{target}/delegate', [CommitmentPlanningController::class, 'delegate'])->name('planning.delegate');
    Route::post('planning/targets/{target}/outputs', [CommitmentPlanningController::class, 'output'])->name('planning.output');
    Route::post('planning/outputs/{output}/validate', [CommitmentPlanningController::class, 'validateOutput'])->name('planning.output-validate');
    Route::post('planning/outputs/{output}/evidence', [CommitmentPlanningController::class, 'supplement'])->name('planning.output-evidence');
    Route::patch('planning/outputs/{output}/claim', [CommitmentPlanningController::class, 'correctClaim'])->name('planning.output-claim');
    Route::post('planning/outputs/{output}/contribution', [CommitmentPlanningController::class, 'contribution'])->name('planning.contribution');
    Route::get('planning/outputs/{output}/download', [CommitmentPlanningController::class, 'download'])->name('planning.output-download');
    Route::get('planning/{plan}', [CommitmentPlanningController::class, 'show'])->name('planning.show');
    Route::post('planning/{plan}/targets', [CommitmentPlanningController::class, 'target'])->name('planning.target');
    Route::post('planning/{plan}/import/{draft}', [CommitmentPlanningController::class, 'import'])->name('planning.import');
    Route::post('planning/{plan}/suggest', [CommitmentPlanningController::class, 'suggest'])->middleware('throttle:5,1')->name('planning.suggest');
    Route::post('planning/{plan}/actions/{action}', [CommitmentPlanningController::class, 'transition'])->name('planning.transition');
    Route::get('planning/{plan}/{format}', [CommitmentPlanningController::class, 'export'])->where('format', 'pdf|excel')->name('planning.export');
    Route::middleware('role:Administrator|Planning Officer|Campus Director')->group(function () {
        Route::get('target-documents', [TargetDocumentController::class, 'index'])->name('target-documents.index');
        Route::post('target-documents', [TargetDocumentController::class, 'store'])->middleware('throttle:10,1')->name('target-documents.store');
        Route::get('target-documents/{document}', [TargetDocumentController::class, 'show'])->name('target-documents.show');
        Route::delete('target-documents/{document}', [TargetDocumentController::class, 'destroy'])->name('target-documents.destroy');
        Route::get('target-documents/{document}/download', [TargetDocumentController::class, 'download'])->name('target-documents.download');
        Route::post('target-documents/{document}/analyze', [TargetDocumentController::class, 'analyze'])->middleware('throttle:5,1')->name('target-documents.analyze');
        Route::post('target-documents/{document}/suggest-offices', [TargetDocumentController::class, 'suggestOffices'])->middleware('throttle:3,1')->name('target-documents.suggest-offices');
        Route::post('target-documents/{document}/hierarchy', [TargetDocumentController::class, 'repairHierarchy'])->middleware('throttle:5,1')->name('target-documents.hierarchy');
        Route::patch('target-documents/{document}/goal', [TargetDocumentController::class, 'updateGoal'])->name('target-documents.goal');
        Route::post('target-documents/{document}/weights', [TargetDocumentController::class, 'divideWeights'])->middleware('throttle:5,1')->name('target-documents.weights');
        Route::post('target-drafts/{draft}/assign-inline', [TargetDocumentController::class, 'assignInline'])->middleware('throttle:10,1')->name('target-drafts.assign-inline');
    });
    Route::middleware('role:Administrator|Planning Officer')->group(function () {
        Route::post('target-documents/{document}/approve-assignments', [TargetDocumentController::class, 'approveAssignments'])->name('target-documents.approve-assignments');
        Route::post('planning/carry-forward/{balance}/review', \App\Http\Controllers\CarryForwardController::class)
            ->whereNumber('balance')->name('planning.carry-forward');
        Route::post('target-drafts/manual', [TargetDocumentController::class, 'manual'])->middleware('throttle:10,1')->name('target-drafts.manual');
        Route::get('target-drafts/{draft}', [TargetDocumentController::class, 'review'])->name('target-drafts.review');
        Route::post('target-drafts/{draft}/assign', [TargetDocumentController::class, 'assign'])->middleware('throttle:10,1')->name('target-drafts.assign');
    });
    Route::get('ratings', HrHeadRatingController::class)->middleware('role:HR|HR Head')->name('ratings.index');
    Route::get('ratings/pdf', [HrHeadRatingController::class, 'pdf'])->middleware('role:HR|HR Head')->name('ratings.pdf');
    Route::post('ratings/ipcr/{ipcr}/explanation', [HrHeadRatingController::class, 'explain'])
        ->middleware(['role:HR Head', 'throttle:8,1'])->name('ratings.explain');
    Route::post('report-attachments/{type}/{report}', [ReportAttachmentController::class, 'store'])->middleware('role:Supervisor|Division Head|Unit Head')->name('report-attachments.store');
    Route::get('report-attachments/{attachment}/download', [ReportAttachmentController::class, 'download'])->middleware('role:Supervisor|Division Head|Unit Head')->name('report-attachments.download');
    Route::get('report-workflow/{type}/{report}/edit', [ReportWorkflowController::class, 'edit'])->name('report-workflow.edit');
    Route::put('report-workflow/{type}/{report}', [ReportWorkflowController::class, 'update'])->name('report-workflow.update');
    Route::post('report-workflow/{type}/{report}/paraphrase', [ReportWorkflowController::class, 'paraphrase'])->middleware('throttle:5,1')->name('report-workflow.paraphrase');
    Route::post('opcrs/{opcr}/campus-wording', [OpcrController::class, 'campusWording'])->middleware('throttle:5,1')->name('opcrs.campus-wording');
    Route::put('report-workflow/{type}/{report}/wording', [ReportWorkflowController::class, 'wording'])->name('report-workflow.wording');
    Route::patch('report-workflow/{type}/{report}/submit', [ReportWorkflowController::class, 'submit'])->name('report-workflow.submit');
    Route::patch('report-workflow/{type}/{report}/return', [ReportWorkflowController::class, 'returnForCorrection'])->name('report-workflow.return');
    Route::patch('opcrs/{opcr}/internal-review', [ReportWorkflowController::class, 'reviewCampus'])->middleware('role:Planning Officer')->name('opcrs.review');
    Route::patch('report-workflow/{type}/{report}/approve', [ReportWorkflowController::class, 'approve'])->name('report-workflow.approve');
    Route::post('report-workflow/ipcr/{report}/suggest-ratings', [ReportWorkflowController::class, 'suggestRatings'])->middleware('throttle:5,1')->name('report-workflow.suggest-ratings');
    Route::post('office-targets/{officeTarget}/upcr', [OfficeTargetController::class, 'linkUpcr'])->middleware('role:Administrator|Planning Officer|Supervisor|Division Head|Unit Head|HR Head')->name('office-targets.link-upcr');
    Route::post('office-targets/{officeTarget}/employees', [OfficeTargetController::class, 'assignEmployees'])->middleware('role:Supervisor|Division Head|Unit Head|HR Head')->name('office-targets.assign-employees');
    Route::post('office-targets/{officeTarget}/take', [OfficeTargetController::class, 'takeTarget'])->middleware('role:Supervisor|Division Head|Unit Head|HR Head')->name('office-targets.take');
    Route::patch('office-targets/{officeTarget}/accept', [OfficeTargetController::class, 'acceptTarget'])->name('office-targets.accept');
    Route::post('office-targets/{officeTarget}/movs', [TargetMovController::class, 'store'])->name('target-movs.store');
    Route::patch('office-targets/{officeTarget}/complete', [TargetMovController::class, 'complete'])->name('target-movs.complete');
    Route::patch('target-movs/{targetMov}/review', [TargetMovController::class, 'review'])->middleware('role:Planning Officer')->name('target-movs.review');
    Route::get('target-movs/{targetMov}/download', [TargetMovController::class, 'download'])->name('target-movs.download');
    Route::get('target-movs/{targetMov}/preview', [TargetMovController::class, 'preview'])->name('target-movs.preview');
    Route::middleware('role:Administrator|Planning Officer|Campus Director|Supervisor|Division Head|Unit Head|HR Head|HR|Employee')->group(function () {
        Route::resource('office-targets', OfficeTargetController::class)->only(['index', 'show']);
        Route::get('office-targets/{officeTarget}/download', [OfficeTargetController::class, 'download'])->name('office-targets.download');
    });
    Route::resource('office-targets', OfficeTargetController::class)->only(['create', 'store', 'edit', 'update'])->middleware('role:Administrator|Planning Officer|Campus Director');

    Route::middleware('role:Administrator|Planning Officer|Campus Director')->group(function () {
        Route::resource('strategic-goals', StrategicGoalController::class)->except(['show']);
        Route::get('strategic-goals/{strategicGoal}/objectives/create', [StrategicObjectiveController::class, 'create'])->name('strategic-objectives.create');
        Route::post('strategic-goals/{strategicGoal}/objectives', [StrategicObjectiveController::class, 'store'])->name('strategic-objectives.store');
        Route::get('strategic-objectives/{strategicObjective}/edit', [StrategicObjectiveController::class, 'edit'])->name('strategic-objectives.edit');
        Route::put('strategic-objectives/{strategicObjective}', [StrategicObjectiveController::class, 'update'])->name('strategic-objectives.update');
        Route::delete('strategic-objectives/{strategicObjective}', [StrategicObjectiveController::class, 'destroy'])->name('strategic-objectives.destroy');
    });

    Route::middleware('role:Administrator|HR|HR Head|HRM Office II')->group(function () {
        Route::resource('offices', OfficeController::class)->only(['index']);
        Route::resource('employees', EmployeeController::class)->only(['index']);
    });

    Route::middleware('role:Administrator|HR|HR Head|HRM Office II')->group(function () {
        Route::resource('employees', EmployeeController::class)->only(['create', 'store']);
    });

    Route::middleware('role:Administrator|HR|HR Head')->group(function () {
        Route::resource('offices', OfficeController::class)->except(['index', 'show']);
        Route::resource('employees', EmployeeController::class)->only(['edit', 'update', 'destroy']);
    });

    Route::middleware('role:Administrator|HR|HR Head|Planning Officer')->group(function () {
        Route::resource('evaluation-cycles', EvaluationCycleController::class)
            ->only(['index', 'create', 'store']);
        Route::patch('evaluation-cycles/{evaluation_cycle}/open', [EvaluationCycleController::class, 'open'])
            ->name('evaluation-cycles.open');
        Route::patch('evaluation-cycles/{evaluation_cycle}/close', [EvaluationCycleController::class, 'close'])
            ->name('evaluation-cycles.close');
        Route::patch('evaluation-cycles/{evaluation_cycle}/chairperson', [EvaluationCycleController::class, 'chairperson'])->name('evaluation-cycles.chairperson');
        Route::patch('evaluation-cycles/{evaluation_cycle}/deadlines', [EvaluationCycleController::class, 'deadlines'])->name('evaluation-cycles.deadlines');
    });

    Route::middleware('role:Administrator|Planning Officer|HR|HR Head|Campus Director|Supervisor|Division Head|Unit Head|HRM Office II')->group(function () {
        Route::resource('opcrs', OpcrController::class)->only(['index']);
    });

    Route::middleware('role:Campus Director')->group(function () {
        Route::resource('opcrs', OpcrController::class)->only(['create', 'store']);
    });

    Route::middleware('role:Administrator|Planning Officer|HR|HR Head|Campus Director|Supervisor|Division Head|Unit Head|HRM Office II')->group(function () {
        Route::resource('dpcrs', DpcrController::class)->only(['index']);
    });

    Route::middleware('role:Supervisor|Division Head|Unit Head|HR|HR Head|Planning Officer')->group(function () {
        Route::resource('dpcrs', DpcrController::class)->only(['create', 'store']);
    });
    Route::middleware('role:Administrator|Planning Officer|HR|HR Head|Campus Director|Supervisor|Division Head|Unit Head')->group(function () {
        Route::resource('evaluations', EvaluationController::class)
            ->only(['index', 'create', 'store', 'show']);
    });

    Route::middleware('role:Administrator|Planning Officer|HR|HR Head|Campus Director|Supervisor|Division Head|Unit Head|Employee|HRM Office II')->group(function () {
        Route::resource('upcrs', UpcrController::class)->only(['index'])->middleware('role:Administrator|Planning Officer|HR|HR Head|Campus Director|Supervisor|Division Head|Unit Head|HRM Office II');
    });

    Route::middleware('role:Supervisor|Division Head|Unit Head|HR|HR Head|Planning Officer')->group(function () {
        Route::resource('upcrs', UpcrController::class)->only(['create', 'store']);
    });

    Route::middleware('role:Administrator|Planning Officer|HR|HR Head|Campus Director|Supervisor|Division Head|Unit Head|Employee|HRM Office II')->group(function () {
        Route::resource('ipcrs', IpcrController::class)->only(['index']);
    });

    // Every personnel role prepares its own IPCR; office assignment scopes the available UPCRs.
    Route::resource('ipcrs', IpcrController::class)->only(['create', 'store']);
    Route::middleware('role:Administrator|Planning Officer|HR|HR Head|Campus Director|Supervisor|Division Head|Unit Head|Employee')->group(function () {
        Route::get('my-targets', [AccomplishmentController::class, 'mine'])->name('my-targets.index');
        Route::get('accomplishments/pdf', [AccomplishmentController::class, 'pdf'])
            ->middleware('throttle:10,1')->name('accomplishments.pdf');
        Route::resource('accomplishments', AccomplishmentController::class)
            ->only(['index', 'create', 'store', 'show', 'edit', 'update']);
        Route::resource('movs', MovController::class)
            ->only(['index', 'create', 'store', 'show']);
        Route::get('movs/{mov}/download', [MovController::class, 'download'])
            ->name('movs.download');
        Route::get('movs/{mov}/preview', [MovController::class, 'preview'])->name('movs.preview');
    });

    Route::middleware('role:Administrator|Planning Officer|HR|HR Head|Campus Director|Supervisor|Division Head|Unit Head|HRM Office II')->group(function () {
        Route::resource('opcrs', OpcrController::class)->only(['show']);
    });

    Route::middleware('role:Administrator|Planning Officer|HR|HR Head|Campus Director|Supervisor|Division Head|Unit Head|HRM Office II')->group(function () {
        Route::resource('dpcrs', DpcrController::class)->only(['show']);
    });

    Route::middleware('role:Administrator|Planning Officer|HR|HR Head|Campus Director|Supervisor|Division Head|Unit Head|Employee|HRM Office II')->group(function () {
        Route::resource('upcrs', UpcrController::class)->only(['show'])->middleware('role:Administrator|Planning Officer|HR|HR Head|Campus Director|Supervisor|Division Head|Unit Head|HRM Office II');
        Route::resource('ipcrs', IpcrController::class)->only(['show']);
    });

    Route::middleware('role:Administrator|Planning Officer|HR|HR Head|Campus Director|Supervisor|Division Head|Unit Head|Employee')->group(function () {
        Route::resource('performance-targets', PerformanceTargetController::class)
            ->only(['index']);
    });

    Route::middleware('role:Administrator|Planning Officer|Campus Director')->group(function () {
        Route::resource('performance-targets', PerformanceTargetController::class)
            ->only(['create']);
    });

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/recent', [NotificationController::class, 'recent'])->name('notifications.recent');
    Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::patch('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');

    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/finished/{type}/{report}', [ReportController::class, 'finished'])->name('reports.finished');
    Route::get('/reports/finished/{type}/{report}/pdf', [ReportController::class, 'finishedPdf'])->name('reports.finished.pdf');
    Route::get('/reports/finished/{type}/{report}/excel', [ReportController::class, 'finishedExcel'])->name('reports.finished.excel');
    Route::get('/reports/finished/{type}/{report}/word', [ReportController::class, 'finishedWord'])->name('reports.finished.word');
    Route::get('/reports/{type}', [ReportController::class, 'show'])->name('reports.show');
    Route::get('/reports/{type}/pdf', [ReportController::class, 'pdf'])->name('reports.pdf');
    Route::get('/reports/{type}/excel', [ReportController::class, 'excel'])->name('reports.excel');
    Route::get('/reports/{type}/word', [ReportController::class, 'word'])->name('reports.word');
});
