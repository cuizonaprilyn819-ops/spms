<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Unit Performance Commitment and Review (UPCR)</title>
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
    </style>
</head>
<body>
@forelse ($forms as $form)
    @php($school = $form['school_format'])
    <section @class(['page' => ! $loop->first])>
        <h1>{{ $form['heading'] }}</h1>
        <p class="commitment">I, <strong>{{ $school['employee'] }}</strong>, <strong>{{ $school['position'] }}</strong> of <strong>{{ $school['office'] }}</strong>, commit to deliver to be rated and agree on the attainment of the following targets in accordance with the indicated measures for the period of <strong>{{ $form['evaluation_period'] }}</strong>.</p>
        <p class="signature"><strong>{{ mb_strtoupper($school['employee']) }}</strong><br>{{ $school['position'] }}<br>Date: ___________</p>
        <table class="approval">
            <colgroup><col style="width:70%"><col style="width:30%"></colgroup>
            <tr><td>Approved by:</td><td>Date:</td></tr>
            <tr><td class="approval-name"><strong>{{ mb_strtoupper($school['approver']) }}</strong><br>{{ implode(', ', array_filter([$school['approver_position'], $school['parent_office']])) }}</td><td class="approval-name">{{ $school['approval_date'] }}</td></tr>
            <tr><td><strong>RATING SCALE</strong></td><td>@foreach ($form['rating_scale'] as $rating){{ $rating }}<br>@endforeach</td></tr>
        </table>
        <table>
            <thead>
                <tr>
                    <th rowspan="2" style="width:20.2%">MFO/PAP</th>
                    <th rowspan="2" style="width:21.5%">Success Indicator<br>(Target + Measure)</th>
                    <th rowspan="2" style="width:5.7%">Alloted Budget</th>
                    <th rowspan="2" style="width:7.8%">Division/ Individuals Accountable</th>
                    <th rowspan="2" style="width:16.7%">Actual Accomplishments</th>
                    <th colspan="4" style="width:15.2%">Rating</th><th rowspan="2" style="width:12.9%">Remarks</th>
                </tr>
                <tr><th style="width:3.7%">Q1</th><th style="width:3.7%">E2</th><th style="width:4.1%">T3</th><th style="width:3.7%">A4</th></tr>
            </thead>
            <tbody>
                @foreach ($school['groups'] as $group)
                    @if ($group['heading'] !== '')
                        <tr class="heading"><td colspan="10">{{ $group['heading'] }}</td></tr>
                    @endif
                    @foreach ($group['titles'] as $title)
                        @if ($title['heading'] !== '')
                            <tr class="heading"><td colspan="10">{{ $title['heading'] }}</td></tr>
                        @endif
                        @foreach ($title['rows'] as $row)
                            <tr class="target">
                                @foreach ($row as $column => $value)
                                    <td @class(['score' => $column >= 5 && $column <= 8])>@foreach (explode("\n", $value) as $line)@unless($loop->first)<br>@endunless{{ $line }}@endforeach</td>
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
                    <tr><td colspan="2"><strong>{{ $label }}</strong></td><td colspan="3"></td><td colspan="3" class="score">{{ $school[$key] }}</td></tr>
                @endforeach
                <tr><td colspan="2">Assessed by:</td><td colspan="3">Reviewed by:</td><td colspan="3">Approved by:</td></tr>
                <tr>
                    <td style="height:65pt;vertical-align:bottom"><strong>{{ mb_strtoupper($school['employee']) }}</strong><br>{{ $school['position'] }}</td><td>Date:</td>
                    <td colspan="2" style="vertical-align:bottom"><strong>{{ mb_strtoupper($school['reviewer']) }}</strong><br>PMT</td><td>Date:</td>
                    <td colspan="2" style="vertical-align:bottom"><strong>{{ mb_strtoupper($school['approver']) }}</strong><br>{{ $school['approver_position'] }}</td><td>Date:<br>{{ $school['approval_date'] }}</td>
                </tr>
            </table>
            <p class="legend">Legend &nbsp; 1- Quality &nbsp;&nbsp;&nbsp; 2 – Efficiency &nbsp;&nbsp;&nbsp; 3 – Timeliness &nbsp;&nbsp;&nbsp; 4 - Average</p>
        </div>
        <div class="page">
            <h2 class="support">Supporting Documents</h2>
            @if ($school['evidence'])
                <ol>@foreach ($school['evidence'] as $file)<li>{{ $file }}</li>@endforeach</ol>
            @endif
        </div>
    </section>
@empty
    <h1>UNIT PERFORMANCE COMMITMENT AND REVIEW (UPCR)</h1>
@endforelse
</body>
</html>
