<?php

namespace App\Services;

use App\Models\{Ipcr, User};

class IpcrPdfFormat
{
    public function data(Ipcr $report, array $matrix): array
    {
        $employee = $report->employee;
        $office = $report->responsibleOffice();
        $reviewer = $office?->planningReviewer ?? User::role('Planning Officer')->first();
        $approver = $report->approvedBy ?? $office?->parentOffice?->head;
        $sections = ['' => []];
        foreach ($matrix['lines'] as $line) {
            $section = $line['category'];
            $row = $line['row'];
            if ($section === '' && $line['goal'] !== '') {
                $section = $line['goal'];
                $prefix = $section."\n";
                if (str_starts_with($row[0], $prefix)) {
                    $row[0] = substr($row[0], strlen($prefix));
                }
            }
            $sections[$section][] = $row;
        }
        if ($matrix['lines']->isEmpty() && filled($report->success_indicators)) {
            $sections[''][] = [$report->success_indicators];
        }
        return [
            'employee' => $employee?->name ?? '',
            'position' => $employee?->positionTitle?->title ?? '',
            'office' => $office?->name ?? '',
            'reviewer' => $reviewer?->name ?? '',
            'reviewer_position' => $reviewer?->positionTitle?->title ?? ($reviewer?->hasRole('Planning Officer') ? 'Planning Officer' : ''),
            'reviewer_office' => $reviewer?->office?->name ?? '',
            'approver' => $approver?->name ?? '',
            'approver_position' => $approver?->positionTitle?->title ?? '',
            'approver_office' => $approver?->office?->name ?? '',
            'approval_date' => $report->approved_at?->format('F j, Y') ?? '',
            'sections' => $sections,
            'average' => $report->average_rating === null ? '' : number_format((float) $report->average_rating, 2),
            'comments' => $report->rating_remarks ?? '',
            'evidence' => $matrix['appendix'],
        ];
    }
}
