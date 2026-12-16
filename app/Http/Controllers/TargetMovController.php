<?php

namespace App\Http\Controllers;

use App\Models\Office;
use App\Models\OfficeTarget;
use App\Models\TargetMov;
use App\Models\User;
use App\Models\WorkflowAudit;
use App\Notifications\TargetCompletedNotification;
use App\Notifications\TargetMovSubmittedNotification;
use App\Notifications\TargetMovReviewNotification;
use App\Services\CommitmentPlanning;
use App\Services\TargetMovReview;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class TargetMovController extends Controller
{
    public function complete(Request $request, OfficeTarget $officeTarget)
    {
        CommitmentPlanning::legacyOnly($officeTarget->evaluationCycle);
        $user = $request->user();
        abort_unless($user->office_id && $officeTarget->offices()->whereKey($user->office_id)->exists(), 403);
        DB::transaction(function () use ($user, $officeTarget) {
            $assignment = DB::table('office_target_employee')->where('office_target_id', $officeTarget->id)->where('user_id', $user->id)->lockForUpdate()->first();
            abort_unless($assignment && $assignment->accepted_at, 403);
            if ($assignment->completed_at) {
                return;
            }
            abort_unless(TargetMov::where('office_target_id', $officeTarget->id)->where('user_id', $user->id)->exists(), 422, 'Submit MOV before marking this target complete.');
            DB::table('office_target_employee')->where('id', $assignment->id)->update(['completed_at' => now(), 'completed_value' => $assignment->completed_value ?? $assignment->allocated_target_value, 'updated_at' => now()]);
            $recipients = User::where('office_id', $user->office_id)->whereHas('roles', fn ($q) => $q->whereIn('name', ['Supervisor', 'Division Head', 'Unit Head', 'HR Head']))->get();
            if ($officeTarget->createdBy?->hasAnyRole(['Campus Director', 'Planning Officer'])) {
                $recipients->push($officeTarget->createdBy);
            }
            $recipients->unique('id')->each(fn ($recipient) => $recipient->notify(new TargetCompletedNotification($officeTarget, $user->name)));
        });

        return back()->with('mov_status', 'Your target is marked complete. Completion notifications have been sent.');
    }

    public function store(Request $request, OfficeTarget $officeTarget)
    {
        CommitmentPlanning::legacyOnly($officeTarget->evaluationCycle);
        $user = $request->user();
        abort_unless($user->office_id
            && $officeTarget->assignedEmployees()->whereKey($user->id)->wherePivotNotNull('accepted_at')->exists()
            && $officeTarget->offices()->whereKey($user->office_id)->exists(), 403);
        $review = app(TargetMovReview::class);
        abort_if($review->uploadsLocked($officeTarget->id, $user->id), 422, TargetMovReview::UPLOAD_LOCKED);
        $data = $request->validate([
            'accomplishment' => ['required', 'string', 'max:5000'],
            'completed_value' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'files' => ['required', 'array', 'min:1', 'max:'.\App\Support\MovUpload::MAX_FILES],
            'files.*' => ['required', ...\App\Support\MovUpload::IMAGE_RULES],
        ]);
        \App\Support\MovUpload::checkTotal($request->file('files'));
        $context = app(\App\Services\MovQuestions::class)->submission($request, 'office:'.$officeTarget->id);
        if ($context && ($context['flow'] ?? null) !== 'files-first' && ! $officeTarget->assignedEmployees()->whereKey($user->id)->first()->pivot->completed_at) {
            $request->validate(['completed_value' => ['required', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2']]);
        }
        if ($context && isset($data['completed_value'])) $context['reported_completed_value'] = $data['completed_value'];
        $paths = [];
        $uploaded = [];
        try {
            DB::transaction(function () use ($officeTarget, $user, $data, $request, $context, $review, &$paths, &$uploaded) {
                OfficeTarget::whereKey($officeTarget->id)->lockForUpdate()->firstOrFail();
                abort_if($review->uploadsLocked($officeTarget->id, $user->id), 422, TargetMovReview::UPLOAD_LOCKED);
                $assignment = DB::table('office_target_employee')->where('office_target_id', $officeTarget->id)->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
                if (isset($data['completed_value'])) {
                    if ($assignment->allocated_target_value === null) {
                        throw ValidationException::withMessages(['completed_value' => 'Ask your head to set an allocation before reporting completion.']);
                    }
                    if ($assignment->completed_at) {
                        throw ValidationException::withMessages(['completed_value' => 'This assignment is already marked complete.']);
                    }
                    DB::table('office_target_employee')->where('id', $assignment->id)->update(['completed_value' => $data['completed_value'], 'updated_at' => now()]);
                }
                foreach ($request->file('files') as $file) {
                    $path = $file->store('target-movs', 'local');
                    abort_unless($path, 500, 'Unable to store the file. Please try again.');
                    $paths[] = $path;
                    $mov = TargetMov::create(['office_target_id' => $officeTarget->id, 'user_id' => $user->id,
                        'office_id' => $user->office_id, 'accomplishment' => $data['accomplishment'],
                        'path' => $path, 'original_name' => $file->getClientOriginalName(), 'submission_context' => $context]);
                }
                $uploaded = TargetMov::whereIn('path', $paths)->get()->all();
                $recipients = app(\App\Services\TargetHierarchy::class)->reportingHeads([$user->office_id]);
                $recipients->push($user);
                if ($officeTarget->createdBy?->hasAnyRole(['Campus Director', 'Planning Officer'])) {
                    $recipients->push($officeTarget->createdBy);
                }
                $movIds = array_map(fn ($file) => $file->id, $uploaded);
                $recipients->unique('id')->each(fn ($recipient) => $recipient->notify(new TargetMovSubmittedNotification($mov, $movIds)));
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($paths);
            throw $exception;
        }

        if (app(TargetMovReview::class)->required($officeTarget)) {
            User::role('Planning Officer')->whereKeyNot($user->id)->get()
                ->filter(fn (User $officer) => app(TargetMovReview::class)->canReviewOffice($officer, $user->office))
                ->each->notify(new TargetMovReviewNotification($uploaded[0]->setRelation('target', $officeTarget), 'pending'));
        }

        foreach ($context ? [$uploaded[0]] : $uploaded as $evidence) {
            app(\App\Services\EvidenceProcessing::class)->queue($evidence, (bool) config('spms.ai.enabled'));
        }

        return back()->with('mov_status', 'MOV submitted successfully. Your office heads and assigning Campus Director have been notified.');
    }

    public function review(Request $request, TargetMov $targetMov, TargetMovReview $review)
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approved,returned'],
            'mov_review_reason' => ['required_if:decision,returned', 'nullable', 'string', 'max:5000'],
        ]);

        $file = DB::transaction(function () use ($request, $targetMov, $review, $data) {
            $target = OfficeTarget::whereKey($targetMov->office_target_id)->lockForUpdate()->firstOrFail();
            $office = $target->offices()->whereKey($targetMov->office_id)->first();
            abort_unless($office && $review->canDecide($request->user(), $targetMov, $office), 403);
            abort_unless($review->required($target), 422, 'This target uses another review workflow.');
            abort_unless($target->assignedEmployees()->whereKey($targetMov->user_id)->where('users.office_id', $office->id)->wherePivotNotNull('accepted_at')->exists(), 422, 'This employee assignment is no longer active.');
            $latest = $review->latest($target->id, $targetMov->user_id, $office->id);
            abort_unless($latest?->is($targetMov), 422, 'Review the latest submission.');
            abort_if($latest->planningReview, 422, 'This submission already has a review decision.');
            abort_if($data['decision'] === 'approved' && ! $review->filesAvailable($latest), 422, 'Every file in the submission must be available before marking the submission as reviewed.');

            WorkflowAudit::record($latest, $data['decision'] === 'approved' ? TargetMovReview::APPROVED : TargetMovReview::RETURNED, null, [
                'reason' => $data['mov_review_reason'] ?? null,
                'target_snapshot' => $data['decision'] === 'approved' ? $review->snapshot($latest) : null,
            ]);

            return $latest->setRelation('target', $target);
        });

        $recipients = collect([$file->employee]);
        if ($data['decision'] === 'approved') {
            $office = Office::findOrFail($file->office_id);
            if ((int) $office->head_id === (int) $file->user_id) {
                $office = $office->parentOffice;
            }
            if ($office) {
                $recipients = $recipients->concat($office->head ? [$office->head] : $office->targetHeads);
            }
        }
        $recipients->filter()->unique('id')->each->notify(
            new TargetMovReviewNotification($file, $data['decision'], $data['mov_review_reason'] ?? null),
        );

        return back()->with('mov_status', $data['decision'] === 'approved' ? 'MOV reviewed. The office head can now rate the submitted IPCR.' : 'MOV returned to the employee.');
    }

    public function download(Request $request, TargetMov $targetMov)
    {
        $this->authorizeFile($request, $targetMov);

        return Storage::disk('local')->download($targetMov->path, $targetMov->original_name);
    }

    public function preview(Request $request, TargetMov $targetMov)
    {
        $this->authorizeFile($request, $targetMov);
        $preview = app(\App\Services\EvidenceFiles::class)->previewPath($targetMov);
        if ($preview) return Storage::disk('local')->response($preview, 'preview.webp', ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        $mime = Storage::disk('local')->mimeType($targetMov->path);
        abort_unless(in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true), 415, 'Preview is available for PDF and images only.');

        return Storage::disk('local')->response($targetMov->path, $targetMov->original_name, [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ], 'inline');
    }

    private function authorizeFile(Request $request, TargetMov $targetMov): void
    {
        $user = $request->user();
        $managed = app(\App\Services\TargetHierarchy::class)->managedOfficeIds($user);
        $canReview = in_array((int) $targetMov->office_id, $managed)
            && $targetMov->target->offices()->whereKey($targetMov->office_id)->exists();
        $isAssigningDirector = $user->hasAnyRole(['Campus Director', 'Planning Officer']) && (int) $targetMov->target->created_by === (int) $user->id;
        $canPlanReview = $user->hasRole('Planning Officer') && $targetMov->target->offices()->whereKey($targetMov->office_id)->get()
            ->contains(fn (Office $office) => app(TargetMovReview::class)->canReviewOffice($user, $office));
        abort_unless((int) $targetMov->user_id === (int) $user->id || $canReview || $isAssigningDirector || $canPlanReview, 403);
        abort_unless(Storage::disk('local')->exists($targetMov->path), 404);
    }
}
