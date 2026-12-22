@php $e = $g->echelle(); $n = count($g->etiquettes); $y = fn ($v) => round(max(0, $v) / $e['max'] * 100, 2); @endphp
@include('statistiques.formes._legende', ['plein' => false])
<div class="g-cadre">
    @include('statistiques.formes._axe')
    <div class="g-plan" role="group" aria-label="{{ $g->titre }}" data-marques>
        @foreach($e['reperes'] as $r)@if($r > 0)<span class="g-ligne" style="bottom: {{ $y($r) }}%"></span>@endif @endforeach
        <svg viewBox="0 0 {{ $n }} 100" preserveAspectRatio="none" aria-hidden="true">
            @foreach(array_reverse($g->series) as $s)
            @foreach($g->traces($s['valeurs'], $e['max']) as $trace)
            @php $points = implode(' ', array_map(fn ($p) => $p[0].','.$p[1], $trace)); @endphp
            {{-- Le lavis ne sert qu'à une série seule : deux aplats se saliraient. --}}
            @if(($g->plus['mesure'] ?? null) && ! ($s['avant'] ?? false) && count($trace) > 1)<polygon points="{{ $trace[0][0] }},100 {{ $points }} {{ end($trace)[0] }},100" style="fill: {{ $s['couleur'] }}; opacity: .1" />@endif
            <polyline points="{{ $points }}" style="stroke: {{ $s['couleur'] }}" />
            @endforeach
            @endforeach
        </svg>
        @isset($g->plus['repere'])<span class="g-repere" style="bottom: {{ $y($g->plus['repere'][1]) }}%"><span>{{ $g->plus['repere'][0] }} : {{ $g->ecrire($g->plus['repere'][1]) }}</span></span>@endisset
        @php $dernier = collect($g->series[0]['valeurs'])->filter(fn ($v) => $v !== null)->keys()->last(); @endphp
        @foreach($g->etiquettes as $i => $etiquette)
        <span class="g-zone" @include('statistiques.formes._bulle', ['b' => $g->bulle($i), 'premier' => $loop->first])>
            @foreach(array_reverse($g->series) as $s)@if(($s['valeurs'][$i] ?? null) !== null)<i class="g-point {{ $i === $dernier && ! ($s['avant'] ?? false) ? 'toujours '.(($etiquette['partiel'] ?? false) ? 'creux' : '') : '' }}" style="bottom: {{ $y($s['valeurs'][$i]) }}%; background: {{ $s['couleur'] }}; color: {{ $s['couleur'] }}"></i>@endif @endforeach
        </span>
        @endforeach
    </div>
    @include('statistiques.formes._abscisses')
</div>
@if($g->etiquettes[$dernier]['partiel'] ?? false)<p class="text-xs text-gray-500 mt-2">Point creux : pas encore terminé.</p>@endif
