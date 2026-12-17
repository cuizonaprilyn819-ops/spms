<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Individual Performance Commitment and Review</title>
    <style>
        @page { margin: 36pt; }
        @if($ipcrArial ?? false)
            @font-face { font-family: Arial; src: url('{{ $ipcrArial }}/arial.ttf'); }
            @font-face { font-family: Arial; font-weight: bold; src: url('{{ $ipcrArial }}/arialbd.ttf'); }
            @font-face { font-family: Arial; font-style: italic; src: url('{{ $ipcrArial }}/ariali.ttf'); }
            @font-face { font-family: Arial; font-weight: bold; font-style: italic; src: url('{{ $ipcrArial }}/arialbi.ttf'); }
        @endif
        body { font: 8pt Arial, Helvetica, sans-serif; color: #000; margin: 0; line-height: 1.1; }
        h1 { font-size: 10pt; text-align: center; margin: 0; line-height: 9pt; }
        p { margin: 0; }
        .commitment { font-size: 9pt; margin: 12pt 0 0 36pt; text-indent: 27pt; min-height: 24pt; line-height: 9pt; }
        .signature { margin: 28pt 0 16pt 684pt; font-size: 9pt; line-height: 9pt; min-height: 36pt; }
        table { border-collapse: collapse; table-layout: fixed; width: 870pt; margin-left: 22.5pt; }
        th, td { border: .5pt solid #000; padding: 0 5pt; vertical-align: top; overflow-wrap: break-word; }
        th { font-weight: normal; text-align: left; }
        tr { page-break-inside: avoid; }
        .opening { font-size: 9pt; margin-bottom: 26pt; }
        .opening td { line-height: 8.4pt; }
        .opening .scale-values { line-height: 9.05pt; }
        .column-guide td { border: 0; padding: 0; height: 0; font-size: 0; line-height: 0; }
        .bottom { vertical-align: bottom; }
        .center { text-align: center; }
        .middle { vertical-align: middle; }
        .sheet { page-break-before: always; }
        .number { padding-left: 18pt; }
        .entry td, .comments { white-space: pre-line; }
        .legend { margin-left: 36pt; font-style: italic; }
        .mov-title { font-size: 11pt; margin: 0 0 12pt; }
        .evidence { margin-bottom: 8pt; white-space: pre-line; }
    </style>
</head>
<body>
@forelse ($forms as $form)
    @php
        $school = $form['school_format'];
        $strategic = array_pad($school['sections']['Strategic Objectives'], 3, null);
        $core = array_pad($school['sections']['Core Functions'], 3, null);
        $other = [];
        foreach (['Support Functions', 'Unclassified Targets'] as $section) {
            foreach ($school['sections'][$section] as $row) {
                $other[] = ['section' => $section, 'row' => $row];
            }
        }
        $other = array_pad($other, 2, null);
        $columns = [319.5, 81.3, 175.3, 42, 36.4, 36, 36.1, 143.4];
    @endphp
    <div @class(['sheet' => !$loop->first])>
        <h1>INDIVIDUAL PERFORMANCE COMMITMENT AND REVIEW (IPCR)</h1>
        <p class="commitment">I, <strong><em><u>{{ $school['employee'] }}</u></em></strong>@if($school['office']), <em>{{ $school['office'] }}</em>@endif, commit to deliver to be rated and agree on the attainment of the following targets in accordance with the indicated measures for the period of <em>{{ $form['evaluation_period'] }}</em>.</p>
        <div class="signature"><strong>{{ mb_strtoupper($school['employee']) }}</strong><br><em>{{ $school['position'] }}</em><br>Date: ___________</div>
        <table class="opening">
            <colgroup><col style="width:269pt"><col style="width:341pt"><col style="width:260pt"></colgroup>
            <tr><td style="width:30.92%">Reviewed by:</td><td style="width:39.20%">Approved by:</td><td style="width:29.88%">Date:</td></tr>
            <tr><td class="bottom" style="height:45.5pt"><strong>{{ mb_strtoupper($school['reviewer']) }}</strong><br>{{ implode(', ', array_filter([$school['reviewer_position'], $school['reviewer_office']])) }}</td><td class="bottom"><strong>{{ mb_strtoupper($school['approver']) }}</strong><br>{{ implode(', ', array_filter([$school['approver_position'], $school['approver_office']])) }}</td><td class="bottom">{{ $school['approval_date'] }}</td></tr>
            <tr><td>&nbsp;</td><td></td><td></td></tr>
            <tr><td><strong>RATING SCALE</strong></td><td></td><td class="scale-values">@foreach($form['rating_scale'] as $scale){{ $scale }}@unless($loop->last)<br>@endunless @endforeach</td></tr>
        </table>
        <table>
            <thead>
                <tr class="column-guide">@foreach($columns as $width)<td style="width:{{ $width / 8.7 }}%"></td>@endforeach</tr>
                <tr><th class="center" style="height:12pt">Success Indicator</th><th rowspan="2" class="center middle">Alloted Budget</th><th rowspan="2" class="center middle">Actual Accomplishments</th><th colspan="4" class="center">Rating</th><th rowspan="2" class="center middle">Remarks</th></tr>
                <tr><th class="center" style="height:13pt">(Target + Measure)</th><th class="center">Q1</th><th class="center">E2</th><th class="center">T3</th><th class="center">A4</th></tr>
            </thead>
            <tbody>
                <tr><td colspan="8" style="height:13pt"><strong>Strategic Objectives ({{ isset($school['weights']['Strategic Objectives']) ? number_format($school['weights']['Strategic Objectives'], 2).'%' : 'Total Percent of the divided weight %' }})</strong></td></tr>
                <tr><td colspan="8" style="height:13.5pt"><strong>SO:</strong></td></tr>
                @foreach($strategic as $index => $row)
                    @include('reports.exports.ipcr-row', ['number' => $index + 1, 'section' => null, 'height' => [43.5, 35.5, 40][$index] ?? 40])
                @endforeach
                <tr><td colspan="8" style="height:16.5pt"><strong>CORE FUNCTIONS ({{ isset($school['weights']['Core Functions']) ? number_format($school['weights']['Core Functions'], 2).'%' : 'Total Percent of the divided weight %' }})</strong></td></tr>
                <tr><td colspan="8" style="height:16.5pt">CF</td></tr>
                @include('reports.exports.ipcr-row', ['row' => $core[0], 'number' => 1, 'section' => null, 'height' => 41.5])
            </tbody>
        </table>
    </div>
    <div class="sheet">
        <table>
            <tbody>
                @foreach(array_slice($core, 1) as $index => $row)
                    @include('reports.exports.ipcr-row', ['number' => $index + 2, 'section' => null, 'height' => 40])
                @endforeach
                <tr><td colspan="8" style="height:18pt">&nbsp;</td></tr>
                @foreach($other as $entry)
                    @include('reports.exports.ipcr-row', ['row' => $entry['row'] ?? null, 'number' => null, 'section' => $entry['section'] ?? null, 'height' => $loop->first ? 35.5 : 44.5])
                @endforeach
                @foreach(['Total Overall Rating', 'Final Average Rating', 'Adjectival Rating'] as $label)
                    <tr><td class="middle" style="height:16.5pt">@if($loop->first)<strong>{{ $label }}</strong>@else{{ $label }}@endif</td><td></td><td></td><td></td><td></td><td></td><td class="center middle">{{ $loop->index === 1 ? $school['average'] : '' }}</td><td></td></tr>
                @endforeach
                <tr><td colspan="8" style="height:16.5pt">&nbsp;</td></tr>
                <tr><td class="middle" colspan="8" style="height:16.5pt"><strong>Comments and Recommendation for Development Purposes</strong></td></tr>
                <tr><td class="comments" colspan="8" style="height:48pt">{{ $school['comments'] }}</td></tr>
            </tbody>
        </table>
        <table>
            <colgroup><col style="width:319.5pt"><col style="width:81.3pt"><col style="width:175.3pt"><col style="width:78.4pt"><col style="width:144.1pt"><col style="width:71.4pt"></colgroup>
            <tr><th class="middle" style="height:16.5pt;width:36.72%"><strong>Discussed with:</strong></th><th class="center middle" style="width:9.35%"><strong>Date</strong></th><th class="middle" style="width:20.15%"><strong>Assessed by:</strong></th><th class="center middle" style="width:9.01%"><strong>Date</strong></th><th class="center middle" style="width:16.56%"><strong>Approved by:</strong></th><th class="center middle" style="width:8.21%"><strong>Date</strong></th></tr>
            <tr>
                <td class="center bottom" style="height:62.5pt; padding-bottom: 12pt"><strong><u>{{ mb_strtoupper($school['employee']) }}</u></strong><br><u>{{ $school['position'] }}</u></td><td></td>
                <td>I hereby certify that I discussed my<br>assessment of the performance with<br>employee.<br><br><br><strong><u>{{ $school['approver'] }}</u></strong><br>{{ implode(', ', array_filter([$school['approver_position'], $school['approver_office']])) }}</td>
                <td></td><td></td><td></td>
            </tr>
        </table>
        <p class="legend">Legend &nbsp;&nbsp;&nbsp; 1- Quality &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp; 2 – Efficiency &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp; 3 – Timeliness &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp; 4 - Average</p>
    </div>
    <div class="sheet">
        <h2 class="mov-title">MEANS OF VERIFICATION (MOV)</h2>
        @foreach($school['evidence'] as $evidence)
            <p class="evidence"><strong>{{ $evidence['reference'] }}. <a href="{{ $evidence['url'] }}">{{ $evidence['name'] }}</a></strong><br>{{ $evidence['description'] }}</p>
        @endforeach
    </div>
@empty
    <h1>INDIVIDUAL PERFORMANCE COMMITMENT AND REVIEW (IPCR)</h1>
    <p>No records available for this report.</p>
@endforelse
</body>
</html>
