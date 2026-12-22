@extends('print.layout')
@section('title', 'États financiers')
@section('service', 'Comptabilité')
@section('contenu')
@php $M = \App\Support\Montant::class; $f = fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('d/m/Y'); $e = $etats; @endphp
<h2 class="titre-doc">Compte de résultat du {{ $f($du) }} au {{ $f($au) }}</h2>
@if($provisoire)<p class="bloc">Document provisoire : la période n'est pas clôturée.</p>@endif
<table class="donnees bloc"><thead><tr><th>Compte</th><th>Intitulé</th><th class="num">Montant (FC)</th></tr></thead><tbody>
@foreach($e['produits'] as $l)<tr><td>{{ $l->compte }}</td><td>{{ $l->libelle }}</td><td class="num">{{ $M::nombre($l->montant) }}</td></tr>@endforeach<tr class="total-row"><td colspan="2">Total des produits</td><td class="num">{{ $M::nombre($e['total_produits']) }}</td></tr>
@foreach($e['charges'] as $l)<tr><td>{{ $l->compte }}</td><td>{{ $l->libelle }}</td><td class="num">{{ $M::nombre($l->montant) }}</td></tr>@endforeach<tr class="total-row"><td colspan="2">Total des charges</td><td class="num">{{ $M::nombre($e['total_charges']) }}</td></tr>
<tr class="total-row"><td colspan="2">{{ $e['resultat'] < 0 ? 'Perte' : 'Bénéfice' }}</td><td class="num">{{ $M::nombre(abs($e['resultat'])) }}</td></tr></tbody></table>
<h2 class="titre-doc">Bilan au {{ $f($au) }}</h2>
@foreach([['Actif', $e['actif'], $e['total_actif']], ['Passif', $e['passif'], $e['total_passif']]] as [$titre, $lignes, $total])<table class="donnees bloc"><thead><tr><th colspan="2">{{ $titre }}</th><th class="num">Montant (FC)</th></tr></thead><tbody>@foreach($lignes as $l)<tr><td>{{ $l->compte }}</td><td>{{ $l->libelle }}</td><td class="num">{{ $M::nombre($l->montant) }}</td></tr>@endforeach<tr class="total-row"><td colspan="2">Total</td><td class="num">{{ $M::nombre($total) }}</td></tr></tbody></table>@endforeach
<div class="signature"><div class="cadre"><div class="ligne">Le comptable</div></div><div class="cadre"><div class="ligne">La direction</div></div></div>
@endsection
