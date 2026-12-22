@php
    $max = max(0.0001, ...array_map(fn ($s) => max([0, ...$s['valeurs']]), $g->series));
    $avant = $g->series[1]['valeurs'] ?? null;
    $l = fn ($v) => $v > 0 ? 'max(2px, '.round($v / $max * 100, 2).'%)' : '0';
    $place = fn (array $textes) => max([0, ...array_map('mb_strlen', $textes)]);
    $textes = array_map(fn ($v) => $g->ecrire($v), $g->series[0]['valeurs']);
    $avants = $avant ? array_map(fn ($v) => 'avant '.$g->ecrire($v, true), $avant) : [];
@endphp
<ol class="g-barres" data-marques style="--v: {{ $place($textes) + 1 }}ch; --a: {{ $avant ? $place($avants).'ch' : '0' }}">
    @foreach($g->etiquettes as $i => $etiquette)
    @php $b = $g->bulle($i); $v = $g->series[0]['valeurs'][$i]; @endphp
    <li data-bulle="{{ json_encode($b, JSON_UNESCAPED_UNICODE) }}">
        @isset($b['u'])<a class="nom" href="{{ $b['u'] }}">{{ $etiquette['court'] }}</a>@else<span class="nom">{{ $etiquette['court'] }}</span>@endisset
        <span class="piste" aria-hidden="true"><i style="width: {{ $l($v) }}; background: var(--graph-1)"></i>@if($avant)<i class="avant" style="width: {{ $l($avant[$i]) }}; background: var(--graph-avant)"></i>@endif</span>
        <span class="valeur">{{ $textes[$i] }}</span>@if($avant)<span class="avant-dit">{{ $avants[$i] }}</span>@endif
    </li>
    @endforeach
</ol>
