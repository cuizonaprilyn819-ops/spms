<?php

namespace App\Services;

use App\Models\{Ipcr, TargetMov, User};

class IpcrPdfFormat
{
    public function data(Ipcr $report, array $matrix, bool $ratedOnly = false): array
    {
        $employee = $report->employee;
        $office = $report->responsibleOffice();
        $reviewer = $report->commitmentPlan?->reviewer ?? $office?->planningReviewer ?? User::role('Planning Officer')->first();
        $average = $report->average_rating;
        if ($report->isApproved() && $report->commitmentPlan && $average === null) {
            $average = app(HrIpcrRating::class)->ratings(collect([$report]))->get($report->id)['facts']['score'] ?? null;
        }
        $approver = $report->approvedBy ?? $office?->parentOffice?->head;
        $sections = ['' => []];
        $weights = [];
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
            if ($section === '') $section = 'Unclassified Targets';
            if (is_numeric($line['weight'])) {
                $weights[$section] = ($weights[$section] ?? 0) + (float) $line['weight'];
            }
            $sections[$section][] = $row;
        }
        if (! $ratedOnly && $matrix['lines']->isEmpty() && filled($report->success_indicators)) {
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
            'weights' => $weights,
            'average' => $average === null ? '' : number_format((float) $average, 2),
            'adjectival' => $average === null ? '' : \App\Models\Evaluation::finalAdjectivalRating((float) $average),
            'comments' => $report->rating_remarks ?? '',
            'evidence' => $matrix['appendix'],
        ];
    }

    public function evidenceImages(array $forms, User $viewer): array
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagepng')) return [];

        $ids = collect($forms)->flatMap(fn ($form) => $form['school_format']['evidence'])
            ->pluck('target_mov_id')->filter()->unique();
        $images = [];
        foreach (TargetMov::whereKey($ids->all())->cursor() as $mov) {
            if (! app(TargetMovReview::class)->canViewFile($viewer, $mov)) continue;
            $files = app(EvidenceFiles::class);
            [$disk, $path] = $files->original($mov);
            $path = $files->previewPath($mov) ?? $path;
            if (! $disk->exists($path) || $disk->size($path) > 10 * 1024 * 1024) continue;
            $bytes = $disk->get($path);
            $info = $bytes ? @getimagesizefromstring($bytes) : false;
            if (! $info || $info[0] * $info[1] > 16000000 || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) continue;
            $original = @imagecreatefromstring($bytes);
            if (! $original) continue;
            $scale = min(1, 1000 / max($info[0], $info[1]));
            $image = imagescale($original, max(1, (int) round($info[0] * $scale)), max(1, (int) round($info[1] * $scale)));
            if (! $image) continue;

            ob_start();
            try {
                $jpeg = function_exists('imagejpeg');
                if ($jpeg ? imagejpeg($image, null, 80) : imagepng($image)) {
                    $images[$mov->id] = 'data:image/'.($jpeg ? 'jpeg' : 'png').';base64,'.base64_encode(ob_get_contents());
                }
            } finally {
                ob_end_clean();
            }
        }

        return $images;
    }
}
