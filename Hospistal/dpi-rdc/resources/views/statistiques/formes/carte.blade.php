@php
    $n = count($g->etiquettes); $pas = $g->pasEtiquettes(($g->plus['large'] ?? false) ? 16 : 8); $u = $g->plus['uniteColonnes'] ?? '';
    $legende = $g->plus['legende'] ?? null; $paliers = $g->paliers();
@endphp
<table class="g-carte" data-marques="{{ $n }}">
    <thead><tr><th><span class="sr-only">{{ $g->entete }}</span></th>@foreach($g->etiquettes as $i => $x)<th scope="col">@if($i % $pas === 0)<span class="{{ intdiv($i, $pas) % 2 ? 'ecran' : '' }}"><b>{{ $x['court'] }}{{ $u }}</b></span>@endif</th>@endforeach</tr></thead>
    <tbody>
        @foreach($g->series as $r => $s)
        <tr><th scope="row" title="{{ $s['nom'] }}">{{ $s['nom'] }}</th>@foreach($s['valeurs'] as $c => $v)<td class="n{{ $g->niveau($v) }}" @include('statistiques.formes._bulle', ['b' => $g->bulleCase($r, $c), 'premier' => $r === 0 && $c === 0])></td>@endforeach</tr>
        @endforeach
    </tbody>
</table>
<p class="g-legende mt-3 !mb-0">
    @foreach(range(0, 5) as $k)<span><i class="plein" style="background: var(--chaleur-{{ $k }})"></i>{{ $legende[$k] ?? ($k === 0 ? 'aucune' : ($k === 5 ? 'plus de '.$g->ecrire($paliers[3]) : 'jusqu\'à '.$g->ecrire($paliers[$k - 1]))) }}</span>@endforeach
</p>
