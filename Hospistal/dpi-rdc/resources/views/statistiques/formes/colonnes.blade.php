@php $e = $g->echelle(); $totaux = $g->totaux(); @endphp
@include('statistiques.formes._legende', ['plein' => true])
<div class="g-cadre">
    @include('statistiques.formes._axe')
    <div class="g-plan" role="group" aria-label="{{ $g->titre }}" data-marques>
        @foreach($e['reperes'] as $r)@if($r > 0)<span class="g-ligne" style="bottom: {{ round($r / $e['max'] * 100, 2) }}%"></span>@endif @endforeach
        @foreach($g->etiquettes as $i => $etiquette)
        <span class="g-zone colonne" @include('statistiques.formes._bulle', ['b' => $g->bulle($i), 'premier' => $loop->first])>
            @if($totaux[$i] > 0)
            <span class="g-pile" style="height: {{ round($totaux[$i] / $e['max'] * 100, 2) }}%">@foreach($g->series as $s)@if(($s['valeurs'][$i] ?? 0) > 0)<span style="flex: {{ round($s['valeurs'][$i] / $totaux[$i] * 100, 2) }}; background: {{ $s['couleur'] }}"></span>@endif @endforeach</span>
            @endif
        </span>
        @endforeach
    </div>
    @include('statistiques.formes._abscisses')
</div>
