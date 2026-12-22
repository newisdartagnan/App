@php $max = max(1, ...array_map(fn ($s) => max([0, ...$s['valeurs']]), $g->series)); $e = fn ($v) => $v > 0 ? 'max(2px, '.round($v / $max * 78, 2).'%)' : '0'; @endphp
@include('statistiques.formes._legende', ['plein' => true])
<div class="g-pyramide" role="group" aria-label="{{ $g->titre }}" data-marques="2">
    @foreach($g->etiquettes as $i => $etiquette)
    @foreach([0, 1] as $k)
    @php $v = $g->series[$k]['valeurs'][$i]; @endphp
    @if($k === 1)<span class="age">{{ $etiquette['court'] }}</span>@endif
    <span class="cote {{ $k ? '' : 'gauche' }}" @include('statistiques.formes._bulle', ['b' => $g->bullePyramide($k, $i), 'premier' => $i === 0 && $k === 0])><i style="width: {{ $e($v) }}; background: {{ $g->series[$k]['couleur'] }}"></i>{{ $g->ecrire($v) }}</span>
    @endforeach
    @endforeach
</div>
