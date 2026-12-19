<?php

namespace App\Services;

use App\Models\CommitmentPlan;
use App\Models\User;

class RoleWorkspace
{
    public function forUser(User $user): array
    {
        $roles = ['Administrator', 'Planning Officer', 'Campus Director', 'Division Head', 'Unit Head', 'HR', 'Employee'];
        $role = collect($roles)->first(fn ($role) => $user->hasRole($role)) ?? $user->roles->first()?->name ?? 'Personnel';
        $planning = route('planning.index');
        $plan = CommitmentPlan::with(['cycle', 'reviewer', 'report'])->where('employee_id', $user->id)
            ->where('level', 'ipcr')->whereHas('cycle', fn ($q) => $q->where('status', 'open'))
            ->latest('id')->first();
        $personal = $plan ? route('planning.show', $plan) : $planning.'#plans';
        $steps = [
            ['title' => 'Accept assigned targets', 'text' => 'Read your approved targets and quantities, then accept once.', 'url' => $personal.'#responsibility'],
            ['title' => 'Record accomplishment + MOV', 'text' => 'Enter your actual total and attach supporting evidence. You may report more than your allocation.', 'url' => $plan ? $personal.'#plan-targets' : $personal],
            ['title' => 'Review AI findings', 'text' => 'Check whether the evidence supports the target and your full claim. Correct the quantity or add evidence when needed.', 'url' => $plan ? $personal.'#plan-targets' : $personal],
            ['title' => 'Prepare IPCR', 'text' => 'After sufficient MOV passes AI checks, preview your IPCR and submit for final performance review.', 'url' => $plan ? $personal.($plan->state === 'approved' ? '#performance-review' : '#responsibility') : route('reports.index')],
        ];
        // Do not send a person to an acceptance form for a missing plan.
        if (! $plan) {
            $steps[0]['url'] = $personal;
        }
        $purpose = match ($role) {
            'Administrator' => 'Prepare accounts, offices, reporting relationships and evaluation periods so users can start their work.',
            'Planning Officer' => 'Turn the uploaded plan into reviewed target assignments, then monitor the assigned work.',
            'Campus Director' => 'Monitor campus commitments and review performance assigned to you. Record your own accomplishments separately.',
            'Division Head' => 'Follow division and unit progress, review work assigned to you, and complete your own IPCR.',
            'Unit Head' => 'Follow unit and employee progress, review work assigned to you, and complete your own IPCR.',
            'HR', 'HR Head' => 'Maintain personnel records, view authorized ratings, and complete your own assigned targets and IPCR.',
            default => 'Accept your targets, report completed work with MOV, and prepare your IPCR.',
        };
        $functions = [];
        if ($user->hasAnyRole(['Administrator', 'Planning Officer'])) {
            $upload = $planning.'#import-targets';
            $documents = route('target-documents.index');
            $steps = [
                ['title' => 'Upload document', 'text' => 'Choose the evaluation period and upload the approved source document.', 'url' => $upload],
                ['title' => 'Analyze with AI', 'text' => 'AI extracts goals, objectives, indicators, weights and suggested recipients with quantities.', 'url' => $documents],
                ['title' => 'Review → Assign → Next', 'text' => 'Review or edit on the same page. Assign approves the commitments, then opens the next target.', 'url' => $documents],
                ['title' => 'Monitor progress', 'text' => 'Follow assigned, reported and validated work. Final performance review happens after accomplishment and MOV.', 'url' => $planning.'#plans'],
            ];
            $functions[] = ['title' => 'Upload & assign targets', 'text' => 'One document page, one target at a time. AI suggestions remain editable.', 'url' => $upload];
            $functions[] = ['title' => 'Continue uploaded document', 'text' => 'Return to AI analysis, review or the next unassigned target.', 'url' => $documents];
        }
        if ($user->hasRole('Administrator')) {
            $steps = [
                ['title' => 'Accounts & roles', 'text' => 'Create personnel accounts and assign the appropriate role and office.', 'url' => route('employees.index')],
                ['title' => 'Offices & reviewers', 'text' => 'Verify reporting relationships, heads, duties and separate reviewers.', 'url' => route('offices.index')],
                ['title' => 'Evaluation period', 'text' => 'Check the period, deadlines and planning readiness before users assign targets.', 'url' => route('evaluation-cycles.index')],
                ['title' => 'Monitor the process', 'text' => 'Check available commitments and progress. Users carry out their own role actions.', 'url' => $planning.'#plans'],
            ];
        }
        if ($user->hasAnyRole(['Campus Director', 'Division Head', 'Unit Head', 'Supervisor', 'Planning Officer', 'Administrator'])) {
            $scope = match ($role) {
                'Campus Director' => 'Campus', 'Division Head' => 'Division', 'Unit Head' => 'Unit', default => 'Office',
            };
            $functions[] = ['title' => $scope.' targets & progress', 'text' => 'View commitments available to you, their allocations, accomplishments and evidence. Each reporting level remains separate.', 'url' => $planning.'#plans'];
        }
        if ($user->hasAnyRole(['HR', 'HR Head', 'Administrator'])) {
            $functions[] = ['title' => 'Personnel records', 'text' => 'Maintain the personnel and office records permitted by your role.', 'url' => route('employees.index')];
        }
        if ($user->hasAnyRole(['HR', 'HR Head'])) {
            $functions[] = ['title' => 'Personnel ratings', 'text' => 'View authorized ratings and performance records.', 'url' => route('ratings.index')];
        }
        if (! $user->hasRole('Administrator')) {
            $functions[] = ['title' => 'My targets & MOV', 'text' => 'Your personal acceptance, actual accomplishment and evidence are recorded together on your target page.', 'url' => $personal];
        }
        $functions[] = ['title' => 'My reports', 'text' => 'Find your PCR forms and their final review status.', 'url' => route('reports.index')];
        $reviews = app(PlanningOrganization::class)->visiblePlans($user)
            ->with(['employee', 'office', 'cycle'])->where('reviewer_id', $user->id)
            ->whereIn('state', ['submitted', 'approved'])->whereHas('cycle', fn ($q) => $q->where('status', 'open'))
            ->latest('id')->limit(10)->get();

        return compact('role', 'purpose', 'steps', 'functions', 'plan', 'personal', 'reviews');
    }
}
