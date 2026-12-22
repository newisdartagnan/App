@if(count($g->series) > 1)
<p class="g-legende">@foreach($g->series as $s)<span><i class="{{ $plein ? 'plein' : '' }}" style="background: {{ $s['couleur'] }}"></i>{{ $s['nom'] }}</span>@endforeach</p>
@endif
