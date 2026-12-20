<?php

namespace App\Http\Controllers;

use App\Models\{PeriodPcrArchive, ReportGeneration};
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

class ArchivedReportController extends Controller
{
    public function __invoke(Request $request, int $archive, ?string $format = null)
    {
        $copy = PeriodPcrArchive::visibleTo($request->user())->findOrFail($archive);
        $summary = $copy->summary;
        $type = $copy->type;
        $data = [
            'title' => strtoupper($type).' · Archived report',
            'type' => $type, 'generatedAt' => $copy->archived_at,
            'forms' => [$copy->snapshot['form']], 'formHeaders' => $copy->snapshot['headers'],
            'headers' => ['Title', 'Period', 'Personnel', 'Office', $summary['rating']['label'], 'Description', 'Approved by', 'Approved on'],
            'rows' => [[$summary['title'], $summary['period'], $summary['person'], $summary['office'],
                $summary['rating']['value'], $summary['rating']['description'], $summary['approved_by'], $summary['approved_on']]],
            'periodCopy' => $copy,
        ];
        if ($format === 'pdf') {
            $pdf = Pdf::loadView('reports.exports.pdf', $data)->setPaper('legal', 'landscape')
                ->download("archived-{$type}-{$copy->id}.pdf");
            ReportGeneration::create(['generated_by' => $request->user()->id, 'report_type' => $type,
                'format' => 'pdf', 'record_ids' => [$copy->report_id], 'snapshot' => ['period_archive_id' => $copy->id],
                'ip_address' => $request->ip()]);

            return $pdf;
        }

        return view('historical-pcrs.period-copy', $data);
    }
}
