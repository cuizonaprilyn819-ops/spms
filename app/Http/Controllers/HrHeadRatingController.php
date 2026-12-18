<?php

namespace App\Http\Controllers;

use App\Models\Evaluation;
use App\Models\Ipcr;
use App\Services\HrIpcrRating;
use App\Services\TargetDocumentAi;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class HrHeadRatingController extends Controller
{
    public function __invoke(Request $request, HrIpcrRating $ratings): View
    {
        $role = $this->role($request);
        $personnel = $this->personnel($role);

        $evaluations = Evaluation::with(['employee.office', 'employee.roles', 'performanceTarget', 'ipcr.officeTarget', 'ratedBy'])
            ->whereHas('employee', $personnel)
            ->latest()
            ->paginate(10, ['*'], 'evaluations_page')
            ->withQueryString();

        $ipcrRatings = Ipcr::with(['employee.office', 'employee.roles', 'approvedBy', ...HrIpcrRating::RELATIONS])
            ->where('status', Ipcr::STATUS_APPROVED)
            ->whereHas('employee', $personnel)
            ->latest('approved_at')
            ->paginate(10, ['*'], 'ipcr_page')
            ->withQueryString();

        $ratedIpcrCount = $ratings->recorded(Ipcr::where('status', Ipcr::STATUS_APPROVED))
            ->whereHas('employee', $personnel)
            ->count();

        $unratedIpcrCount = Ipcr::where('status', Ipcr::STATUS_APPROVED)
            ->whereNull('average_rating')
            ->whereDoesntHave('ratingEvaluation', fn ($evaluation) => $evaluation->whereColumn('evaluations.employee_id', 'ipcrs.employee_id'))
            ->whereDoesntHave('commitmentPlan')
            ->whereHas('employee', $personnel)
            ->count();

        $ipcrDetails = $ratings->ratings($ipcrRatings->getCollection());

        return view('ratings.hr-head', compact('evaluations', 'ipcrRatings', 'ipcrDetails', 'ratedIpcrCount', 'unratedIpcrCount', 'role'));
    }

    public function explain(Ipcr $ipcr, HrIpcrRating $ratings, TargetDocumentAi $ai): RedirectResponse
    {
        $report = Ipcr::whereKey($ipcr->id)->where('status', Ipcr::STATUS_APPROVED)
            ->whereHas('employee', $this->personnel(null))->with(HrIpcrRating::RELATIONS)->firstOrFail();
        $details = $ratings->ratings(collect([$report]))[$report->id];
        if (! $details['facts']) {
            return back()->withErrors(['rating_explanation' => 'An approved score is needed to generate remarks.']);
        }
        try {
            $explanation = $ai->explainIpcrRating($details['facts']);
        } catch (\RuntimeException $exception) {
            return back()->withErrors(['rating_explanation' => $exception->getMessage()]);
        }

        $fingerprint = $ratings->fingerprint($details['facts']);
        DB::transaction(function () use ($report, $ratings, $explanation, $fingerprint) {
            $current = Ipcr::whereKey($report->id)->where('status', Ipcr::STATUS_APPROVED)
                ->with(HrIpcrRating::RELATIONS)->lockForUpdate()->firstOrFail();
            $facts = $ratings->ratings(collect([$current]))[$current->id]['facts'];
            abort_unless($facts && $ratings->fingerprint($facts) === $fingerprint, 422, 'The IPCR score changed. Generate the remarks again.');
            $context = $ratings->context($current);
            $context['hr_rating_explanation'] = ['fingerprint' => $fingerprint, 'text' => $explanation];
            $current->forceFill(['target_context' => json_encode($context, JSON_THROW_ON_ERROR)])->save();
        });

        return back()->with('status', 'AI remarks are ready for HR review.');
    }

    public function pdf(Request $request, HrIpcrRating $ratings): Response
    {
        $role = $this->role($request);
        $personnel = $this->personnel($role);

        $evaluations = Evaluation::with(['employee.office', 'performanceTarget', 'ipcr.officeTarget', 'ratedBy'])
            ->whereHas('employee', $personnel)->latest()->get();
        $ipcrRatings = Ipcr::with(['employee.office', 'approvedBy', ...HrIpcrRating::RELATIONS])
            ->where('status', Ipcr::STATUS_APPROVED)
            ->where(fn ($reports) => $reports->where(fn ($recorded) => $ratings->recorded($recorded))->orWhereHas('commitmentPlan'))
            ->whereHas('employee', $personnel)
            ->latest('approved_at')->get();
        $ipcrDetails = $ratings->ratings($ipcrRatings);
        $ipcrRatings = $ipcrRatings->filter(fn (Ipcr $report) => $ipcrDetails[$report->id]['facts'] !== null);

        return Pdf::loadView('ratings.pdf', compact('evaluations', 'ipcrRatings', 'ipcrDetails', 'role'))
            ->setPaper('a4', 'landscape')
            ->download(($role ? strtolower($role) : 'all').'-ratings-'.now()->format('Y-m-d').'.pdf');
    }

    private function role(Request $request): ?string
    {
        $role = $request->query('role');

        return in_array($role, ['Employee', 'Supervisor', 'Division Head', 'Unit Head'], true) ? $role : null;
    }

    private function personnel(?string $role): \Closure
    {
        return static function ($query) use ($role): void {
            $query->whereHas('roles', fn ($roles) => $roles->whereIn('name', $role ? [$role] : ['Employee', 'Supervisor', 'Division Head', 'Unit Head']));
        };
    }
}
