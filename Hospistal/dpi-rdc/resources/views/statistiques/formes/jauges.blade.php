@if($g->etiquettes === [])<p class="py-6 text-center text-gray-500 text-sm">Aucun service n'a de lit enregistré.</p>@else
<p class="text-xs text-gray-500 mb-1">Taux d'occupation, et lits occupés sur le total du service.</p>
<ol class="g-barres" style="--v: 7ch; --a: 16ch">
    @foreach($g->etiquettes as $i => $etiquette)
    @php [$n, $total] = [$g->series[0]['valeurs'][$i], $g->series[1]['valeurs'][$i]]; $taux = $total > 0 ? $n / $total * 100 : 0; $lien = $g->plus['liens'][$i] ?? null; @endphp
    <li>
        @if($lien)<a class="nom" href="{{ $lien }}">{{ $etiquette['court'] }}</a>@else<span class="nom">{{ $etiquette['court'] }}</span>@endif
        <span class="piste jauge" aria-hidden="true"><i style="width: {{ round(min(100, $taux), 1) }}%; background: var(--graph-1)"></i></span>
        <span class="valeur">{{ \App\Support\Montant::pourcent($taux) }}</span><span class="avant-dit">@if($total > 0 && $n >= $total)complet · @endif{{ $n }} / {{ $total }}</span>
    </li>
    @endforeach
</ol>
@endif
