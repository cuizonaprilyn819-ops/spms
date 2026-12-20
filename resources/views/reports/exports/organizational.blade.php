<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $forms[0]['heading'] ?? strtoupper($type) }}</title>
    <style>
        @page { size: legal landscape; margin: 36pt; }
        body { margin: 0; font-family: Arial, 'DejaVu Sans', sans-serif; font-size: 9pt; line-height: 1.2; }
        h1 { margin: 12pt 0 16pt; text-align: center; font-size: 12pt; }
        .commitment { margin: 0 24pt 21pt 36pt; text-indent: 27pt; }
        .signature { margin: 0 0 15pt 73%; }
        table { border-collapse: collapse; table-layout: fixed; width: 93%; margin: 0 auto; }
        th, td { border: .5pt solid #000; padding: 2pt 4pt; vertical-align: top; overflow-wrap: break-word; }
        th { font-weight: normal; text-align: center; vertical-align: middle; }
        thead { display: table-header-group; }
        .approval { width: 93%; margin-bottom: 10pt; }
        .approval-name { height: 40pt; vertical-align: bottom; }
        .heading { font-weight: bold; page-break-after: avoid; }
        .target td { height: 32pt; }
        .score { text-align: center; }
        .closing { margin-top: 8pt; page-break-inside: avoid; }
        .page { page-break-before: always; }
        .legend { margin-left: 36pt; font-style: italic; }
        .support { font-size: 14pt; }
        body.dpcr { font-family: Helvetica, sans-serif; font-size: 10pt; line-height: 1; }
        .dpcr h1 { margin: 0 0 12pt; }
        .dpcr .commitment { margin: 0 10pt 29pt 36pt; }
        .dpcr .commitment strong { font-style: italic; text-decoration: underline; }
        .dpcr .commitment .period { font-weight: normal; font-style: normal; text-decoration: none; }
        .dpcr .signature { margin: 0 0 15pt 73%; }
        .dpcr .approval { margin-bottom: 0; }
        .dpcr .approval-name:first-child { text-align: center; }
        .dpcr th, .dpcr td { padding: 1pt 4pt; }
        .dpcr .score { padding-left: 1pt; padding-right: 1pt; white-space: nowrap; }
        .dpcr .target { font-size: 9.5pt; }
        .dpcr .target td:nth-child(3) { font-style: italic; }
        .opcr .commitment { margin-bottom: 9pt; }
        .opcr .closing { margin-top: 4pt; }
        .opcr .legend { margin-top: 6pt; margin-bottom: 0; }
        .opcr .target td:last-child { font-size: 8.5pt; }
        .opcr .rating-scale { padding: 5pt; line-height: 1.25; }
        .opcr .signature { margin-bottom: 10pt; }
        .opcr .target td, .opcr th { padding: 3pt; }
        .opcr .target td { line-height: 1.13; }
        .opcr .heading td { padding-top: 3pt; padding-bottom: 3pt; }
        .opcr .closing td { padding: 3pt; }
        .opcr .approval { margin-bottom: 8pt; }
        .opcr .approval td { vertical-align: middle; }
        .opcr .evidence { page-break-inside: avoid; }
    </style>
</head>
@php($office = $type === 'opcr')
@php($division = $office || $type === 'dpcr')
<body @class(['dpcr' => $division, 'opcr' => $office])>
@php($columnCount = $division ? 11 : 10)
@forelse ($forms as $form)
    @php($school = $form['school_format'])
    <section @class(['page' => ! $loop->first])>
        <h1>{{ $form['heading'] }}</h1>
        <p class="commitment">I, <strong>{{ $school['employee'] }}</strong>, <strong>{{ $school['position'] }}</strong> of <strong>{{ $school['office'] }}</strong>, {{ $office ? 'commit to deliver and agree to be rated on the attainment' : 'commit to deliver to be rated and agree on the attainment' }} of the following targets in accordance with the indicated measures for the period of <strong class="period">{{ $form['evaluation_period'] }}</strong>.</p>
        <p class="signature"><strong>{{ mb_strtoupper($school['employee']) }}</strong><br>{{ $school['position'] }}<br>Date: ___________</p>
        <table class="approval">
            <colgroup><col style="width:{{ $division ? 50.5 : 70 }}%"><col style="width:{{ $division ? 49.5 : 30 }}%"></colgroup>
            @unless ($office)
            <tr><td>Approved by:</td><td>Date:</td></tr>
            <tr><td class="approval-name"><strong>{{ mb_strtoupper($school['approver']) }}</strong><br>{{ implode(', ', array_filter([$school['approver_position'], $school['parent_office']])) }}</td><td class="approval-name">{{ $school['approval_date'] }}</td></tr>
            @endunless
            @if ($office)
            <tr><td colspan="2" class="rating-scale"><strong>RATING SCALE</strong> &nbsp; &nbsp; {{ implode('     /     ', $form['rating_scale']) }}</td></tr>
            @else
            <tr><td><strong>RATING SCALE</strong></td><td>@foreach ($form['rating_scale'] as $rating){{ $rating }}<br>@endforeach</td></tr>
            @endif
        </table>
        @if ($office)
            <table><tr class="heading"><td>BREAKTHROUGH GOAL</td></tr></table>
        @endif
        <table>
            <thead>
                <tr>
                    @if ($office)
                        <th rowspan="2" style="width:13%">Program</th>
                        <th rowspan="2" style="width:13%">Program Outcomes</th>
                    @elseif ($division)
                        <th rowspan="2" style="width:17%">Objectives</th>
                        <th rowspan="2" style="width:16%">Program/Project/Activity<br>(PPA)</th>
                    @else
                        <th rowspan="2" style="width:20.2%">MFO/PAP</th>
                    @endif
                    <th rowspan="2" style="width:{{ $office ? 20 : ($division ? 17.5 : 21.5) }}%">Success Indicator<br>(Target + Measure)</th>
                    <th rowspan="2" style="width:{{ $division ? 8 : 5.7 }}%">{{ $office ? 'Allotted' : 'Alloted' }} Budget</th>
                    <th rowspan="2" style="width:{{ $office ? 11 : 7.8 }}%">Division/ Individuals Accountable</th>
                    <th rowspan="2" style="width:{{ $office ? 12 : ($division ? 11 : 16.7) }}%">{{ $division ? 'Accomplishments' : 'Actual Accomplishments' }}</th>
                    <th colspan="4" style="width:{{ $office ? 13 : ($division ? 12.5 : 15.2) }}%">Rating</th><th rowspan="2" style="width:{{ $office ? 10 : ($division ? 10.2 : 12.9) }}%">Remarks</th>
                </tr>
                <tr><th style="width:{{ $division ? 3 : 3.7 }}%">Q1</th><th style="width:{{ $division ? 3 : 3.7 }}%">E2</th><th style="width:{{ $division ? 3.5 : 4.1 }}%">T3</th><th style="width:{{ $division ? 3 : 3.7 }}%">A4</th></tr>
            </thead>
            <tbody>
                @foreach ($school['groups'] as $group)
                    @if ($group['heading'] !== '')
                        <tr class="heading"><td colspan="{{ $columnCount }}">{{ $group['heading'] }}</td></tr>
                    @endif
                    @foreach ($group['titles'] as $title)
                        @if ($title['heading'] !== '')
                            <tr class="heading"><td colspan="{{ $columnCount }}">{{ $title['heading'] }}</td></tr>
                        @endif
                        @foreach ($title['rows'] as $row)
                            <tr class="target">
                                @foreach ($row as $column => $value)
                                    <td @class(['score' => $column >= $columnCount - 5 && $column < $columnCount - 1])>@foreach (explode("\n", $value) as $line)@unless($loop->first)<br>@endunless{{ $line }}@endforeach</td>
                                @endforeach
                            </tr>
                        @endforeach
                    @endforeach
                @endforeach
            </tbody>
        </table>
        <div class="closing">
            <table>
                @foreach (['Total Overall Rating' => 'overall', 'Final Average Rating' => 'average', 'Adjectival Rating' => 'adjectival'] as $label => $key)
                    @if ($office)
                        <tr><td style="width:72%"><strong>{{ $label }}</strong></td><td class="score">{{ $school[$key] }}</td></tr>
                    @elseif ($division)
                        <tr>
                            @foreach ([15.5, 13.5, 14.5, 7.5, 9.5, 11.5, 4, 4, 3.5, 3.5, 13] as $column => $width)
                                <td style="width:{{ $width }}%" @class(['score' => $column > 0])>{{ $column === 0 ? $label : ($column === ($key === 'adjectival' ? 10 : 9) ? $school[$key] : '') }}</td>
                            @endforeach
                        </tr>
                    @else
                        <tr><td colspan="2"><strong>{{ $label }}</strong></td><td colspan="3"></td><td colspan="3" class="score">{{ $school[$key] }}</td></tr>
                    @endif
                @endforeach
            @if ($division)
                </table>
                <table>
            @endif
            @if ($office)
                <tr><td style="width:35%">Assessed by</td><td style="width:15%">Date</td><td style="width:35%">Reviewed by</td><td style="width:15%">Date</td></tr>
                <tr>
                    <td style="height:40pt;vertical-align:bottom"><strong>{{ mb_strtoupper($school['employee']) }}</strong><br>{{ $school['position'] }}</td><td></td>
                    <td style="vertical-align:bottom"><strong>{{ mb_strtoupper($school['reviewer']) }}</strong><br>{{ $school['reviewer_role'] }}</td><td></td>
                </tr>
            @else
                <tr><td colspan="2">Assessed by:</td><td colspan="3">Reviewed by:</td><td colspan="3">Approved by:</td></tr>
                <tr>
                    <td style="height:65pt;vertical-align:bottom"><strong>{{ mb_strtoupper($school['employee']) }}</strong><br>{{ $school['position'] }}</td><td>Date:</td>
                    <td colspan="2" style="vertical-align:bottom"><strong>{{ mb_strtoupper($school['reviewer']) }}</strong><br>PMT</td><td>Date:</td>
                    <td colspan="2" style="vertical-align:bottom"><strong>{{ mb_strtoupper($school['approver']) }}</strong><br>{{ $school['approver_position'] }}</td><td>Date:<br>{{ $school['approval_date'] }}</td>
                </tr>
            @endif
            </table>
            <p class="legend">Legend &nbsp; 1- Quality &nbsp;&nbsp;&nbsp; 2 – Efficiency &nbsp;&nbsp;&nbsp; 3 – Timeliness &nbsp;&nbsp;&nbsp; 4 - Average</p>
        </div>
        @if ($school['evidence'] || $form['approved'])
        <div class="page">
            <h2 class="support">Supporting Documents</h2>
            @if ($school['evidence'])
                @foreach ($school['evidence'] as $file)
                    <div class="evidence">
                    <p><strong>{{ $file['reference'] }}</strong> <a href="{{ $file['url'] }}">{{ $file['name'] }}</a>
                        @if (filled($file['description']))<br>{{ $file['description'] }}@endif
                    </p>
                    @if(isset($ipcrEvidenceImages[$file['image_id'] ?? $file['target_mov_id'] ?? null]))
                        <img src="{{ $ipcrEvidenceImages[$file['image_id'] ?? $file['target_mov_id']] }}" alt="{{ $file['name'] }}" style="max-width:640pt; max-height:320pt; margin-bottom:12pt">
                    @endif
                    </div>
                @endforeach
            @endif
        </div>
        @endif
    </section>
@empty
    <h1>{{ $office ? 'OFFICE PERFORMANCE COMMITMENT AND REVIEW (OPCR)' : ($division ? 'DEVELOPMENT PERFORMANCE COMMITMENT AND REVIEW (DPCR)' : 'UNIT PERFORMANCE COMMITMENT AND REVIEW (UPCR)') }}</h1>
@endforelse
</body>
</html>
