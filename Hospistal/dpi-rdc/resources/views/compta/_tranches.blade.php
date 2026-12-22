@foreach(array_keys($tranches) as $t)<td class="num {{ $t === 'plus_90' && $ligne[$t] > 0 ? 'text-red-700' : '' }}">@nb($ligne[$t])</td>@endforeach
