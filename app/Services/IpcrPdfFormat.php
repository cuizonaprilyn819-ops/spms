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
        $sections = ['' => [], 'Strategic Objectives' => [], 'Core Functions' => [], 'Support Functions' => []];
        $weights = [];
        foreach ($matrix['lines'] as $line) {
            $section = $this->section($line['category']);
            $row = $line['row'];
            if ($section === '' && $line['category'] !== '') {
                $row[0] = $line['category']."\n".$row[0];
            }
            $sections[$section][] = $row;
            $weights[$section][] = $line['weight'];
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
            'weights' => collect($weights)->map(fn ($items) => in_array(null, $items, true) ? null : array_sum($items))->all(),
            'average' => $report->average_rating === null ? '' : number_format((float) $report->average_rating, 2),
            'comments' => $report->rating_remarks ?? '',
            'evidence' => $matrix['appendix'],
        ];
    }

    private function section(string $label): string
    {
        $label = strtolower($label);
        return match (true) {
            str_contains($label, 'strategic') => 'Strategic Objectives',
            str_contains($label, 'core') => 'Core Functions',
            str_contains($label, 'support') => 'Support Functions',
            default => '',
        };
    }
}
