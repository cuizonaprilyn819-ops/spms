<tr class="entry">
    <td class="number" style="height:{{ $height }}pt; width:{{ $columns[0] / 8.7 }}%">@if(isset($number)){{ $number }}. @endif @if(!empty($section))<strong>{{ strtoupper($section) }}</strong><br>@endif{{ $row[0] ?? '' }}</td>
    @foreach(range(1, 7) as $column)
        <td @class(['center' => $column >= 3 && $column <= 6]) style="width:{{ $columns[$column] / 8.7 }}%">{{ $row[$column] ?? '' }}</td>
    @endforeach
</tr>
