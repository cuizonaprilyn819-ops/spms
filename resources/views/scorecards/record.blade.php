@php($assessment = $card->assessment)
@php($layout = $card->layout)
<h2>{{ $layout['designation'] }}</h2>
@if($assessment)
    <h3>{{ $card->stage==='approved' ? 'Final' : 'Provisional' }} rating &middot; {{ number_format($assessment['total'],3) }} / 5 &middot; {{ $assessment['adjective'] }}</h3>
@endif
@if($layout['reason'] ?? null)<p>Weight decision &middot; {{ $layout['reason'] }}</p>@endif
<table class="my-4 w-full text-left text-sm">
    <thead><tr><th>Function</th><th>Section</th><th>Original</th><th>Confirmed</th><th>Mean</th><th>Points</th></tr></thead>
    <tbody>
    @foreach($assessment['sections'] ?? $sections as $part)
        <tr class="border-t"><td>{{ ucfirst($part['category']) }}</td><td>{{ $part['name'] }}</td><td>{{ $part['original'] }}%</td><td>{{ $part['weight'] }}%</td><td>{{ $part['mean'] ?? '-' }}</td><td>{{ $part['points'] ?? '-' }}</td></tr>
    @endforeach
    </tbody>
</table>
<p>Q = Quality &middot; E = Efficiency &middot; T = Timeliness &middot; A = Average</p>
<table class="my-4 w-full text-left text-sm">
    <thead><tr><th>Objective and activity</th><th>Success indicator and standard</th><th>Accountable / PHP</th><th>Actual accomplishments and evidence</th><th>Q</th><th>E</th><th>T</th><th>A</th><th>Remarks</th></tr></thead>
    <tbody>
    @foreach($assessment['lines'] ?? $lines as $id=>$line)
        @php($row = $layout['rows'][$id] ?? [])
        <tr class="border-t align-top">
            <td class="py-3 pr-2"><strong>{{ $sections[$row['section'] ?? -1]['name'] ?? 'Unassigned' }}</strong><br>{{ $row['objective'] ?? '' }}<br>{{ $row['activity'] ?? '' }}</td>
            <td class="py-3 pr-2"><strong>#{{ $id }} {{ $line['title'] }}</strong><br>{{ $line['indicator'] }}
                @if($row['local_indicator'] ?? null)<br>Local &middot; {{ $row['local_indicator'] }}@endif
                <br>{{ $line['target'] }} {{ $line['unit'] }} by {{ $line['deadline'] }}<br>{{ $line['standards'] }}<br>Source &middot; {{ $line['source'] }}
                @if($line['parent'])<br>Parent #{{ $line['parent'] }}@endif
                @if($line['duty'] ?? null)<br>Independent duty &middot; {{ $line['duty'] }}@endif
            </td>
            <td class="py-3 pr-2">{{ $row['accountable'] ?? '-' }}<br>{{ isset($row['budget']) ? number_format($row['budget'],2) : '-' }}</td>
            <td class="py-3 pr-2">Reported {{ $line['reported'] ?? '-' }}<br>Validated {{ $line['validated'] ?? '-' }}<br>{{ $line['pending'] }} pending
                @foreach($line['outputs'] as $output)<br>{{ $output['reference'] }} ({{ $output['mode'] }} {{ isset($output['denominator']) ? $output['numerator'].'/'.$output['denominator'] : $output['quantity'] }}) &middot; {{ $output['details'] }} ({{ $output['validated_at'] ? 'validated' : 'pending' }})
                    @if($line['contributor'] ?? false)<br>Contribution · {{ $output['contribution'] ?? 'Not recorded' }}@endif
                @endforeach
            </td>
            @foreach(['q','e','t','average'] as $metric)<td class="p-2">{{ $line[$metric] ?? '-' }}</td>@endforeach
            <td class="py-3">{{ ($line['status'] ?? '')==='na' ? 'N/A' : '' }} {{ $line['remarks'] ?? '' }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
<h3>Signatories and decision history</h3>
@if($plan->agreed_at)<p>Employee agreement &middot; {{ $plan->employee?->name }} &middot; {{ $plan->agreed_at }}</p>@endif
<p>Commitments &middot; {{ $plan->reviewer->name }}
@if($card->commitment_approver_id) &rarr; {{ $layout['names']['commitment_approver_id'] }}@endif
 &middot; {{ ucfirst($plan->state) }} {{ $plan->approved_at?->toDateString() }}</p>
<p>Assessment &middot; {{ $layout['names']['assessor_id'] }}
@if($card->reviewer_id) | Review &middot; {{ $layout['names']['reviewer_id'] }}@endif
 | Approval &middot; {{ $layout['names']['approver_id'] }}</p>
@foreach($card->decisions as $decision)
    <p>{{ $decision['at'] }} &middot; {{ $decision['name'] }} &middot; {{ ucfirst($decision['action']) }} {{ $decision['notes'] }}</p>
@endforeach
