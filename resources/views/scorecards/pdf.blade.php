<!doctype html>
<html lang="en"><head><meta charset="utf-8"><style>
body{font:9pt "DejaVu Sans",sans-serif;color:#153046}
h1,h2,h3,p{margin:4pt 0}table{border-collapse:collapse;width:100%;margin:9pt 0;font-size:8pt}
th{background:#e7eff5;text-align:left}td,th{border:0.5pt solid #a9b8c3;padding:4pt;vertical-align:top;overflow-wrap:anywhere}
</style></head><body>
<h1>{{ $plan->level_label }} &middot; Performance Commitment and Review</h1>
<p>{{ $plan->office->name }} &middot; {{ $plan->employee?->name ?? $plan->office->head?->name }} &middot; {{ $plan->cycle->label }} &middot; Revision {{ $plan->revision }} &middot; {{ $card->stage==='approved' ? 'APPROVED' : 'DRAFT / '.strtoupper($card->stage) }}</p>
@include('scorecards.record')
@foreach($card->assessment['flags'] ?? $flags as $flag)<p>{{ $flag }}</p>@endforeach
</body></html>
