<html>
<head>
    <meta charset="utf-8">
</head>
<body>
    <table>
        <tr>
            <th colspan="{{ count($headers) }}">{{ $title }}</th>
        </tr>
        <tr>
            <td colspan="{{ count($headers) }}">Generated {{ $generatedAt->format('F d, Y h:i A') }}</td>
        </tr>
        <tr>
            @foreach ($headers as $header)
                <th>{{ $header }}</th>
            @endforeach
        </tr>
        @forelse ($rows as $row)
            <tr>
                @foreach ($row as $cell)
                    <td>{{ $cell }}</td>
                @endforeach
            </tr>
        @empty
            <tr>
                <td colspan="{{ count($headers) }}">No records available for this report.</td>
            </tr>
        @endforelse
    </table>

    @foreach ($forms as $form)
        <br>
        <table>
            <tr>
                <th colspan="{{ count($formHeaders) }}">{{ $form['heading'] }}</th>
            </tr>
            <tr>
                <td colspan="{{ count($formHeaders) }}">{{ $form['commitment'] }}</td>
            </tr>
            <tr><td colspan="{{ count($formHeaders) }}">Strategic Program: {{ $form['strategic_program'] ?? '' }}</td></tr>
            <tr><td colspan="{{ count($formHeaders) }}">Program Outcome: {{ $form['program_outcome'] ?? '' }}</td></tr>
            @foreach($form['linked_pcrs'] ?? [] as $level => $title)<tr><td colspan="{{ count($formHeaders) }}">Linked {{ $level }} · {{ $title }}</td></tr>@endforeach
            @if(empty($form['rows']) && ($form['success_indicators'] ?? null))<tr><td colspan="{{ count($formHeaders) }}">Success Indicators: {{ $form['success_indicators'] }}</td></tr>@endif
            <tr>
                <td colspan="{{ count($formHeaders) }}">Prepared By: {{ $form['prepared_name'] }} - {{ $form['prepared_position'] }}</td>
            </tr>
            @if($type === 'opcr')
            <tr><td colspan="{{ count($formHeaders) }}">Reviewer: {{ $form['reviewed_by'] }}</td></tr>
            <tr><th colspan="{{ count($formHeaders) }}">BREAKTHROUGH GOAL</th></tr>
            @else
            <tr>
                <td colspan="{{ count($formHeaders) }}">Approved By: {{ $form['approved_by'] }} - {{ $form['approved_position'] }}</td>
            </tr>
            @endif
            <tr>
                @foreach ($formHeaders as $header)
                    <th>{{ $header }}</th>
                @endforeach
            </tr>
            @forelse ($form['rows'] as $row)
                <tr>
                    @foreach ($row as $cell)
                        <td>{{ $cell }}</td>
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td colspan="{{ count($formHeaders) }}">No performance targets encoded yet.</td>
                </tr>
            @endforelse
        </table>
        @if ($form['overall'] ?? null)<p>Final average rating · {{ $form['overall'] }}</p>@endif
        @if ($form['mov_appendix'])
            <table>
                <tr><th colspan="3">MEANS OF VERIFICATION (MOV)</th></tr>
                @foreach ($form['mov_appendix'] as $evidence)
                    <tr><td>{{ $evidence['reference'] }}</td><td><a href="{{ $evidence['url'] }}">{{ $evidence['name'] }}</a></td><td>{{ $evidence['description'] }}</td></tr>
                @endforeach
            </table>
        @endif
    @endforeach
</body>
</html>
