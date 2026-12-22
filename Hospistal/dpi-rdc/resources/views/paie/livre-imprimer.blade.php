@extends('print.layout')
@section('title', 'Livre de paie '.$periode->mois)
@section('service', 'Livre de paie')
@section('contenu')
@php $M = \App\Support\Montant::class; $cols = ['brut' => 'Brut', 'cnss_agent' => 'CNSS', 'ipr' => 'IPR', 'avances' => 'Avances', 'autres_retenues' => 'Autres', 'net' => 'Net']; @endphp
<style>@page { size: A4 landscape; } body { max-width: 1100px; } table.donnees td, table.donnees th { padding: 4px 6px; font-size: 11px; }</style>
<h2 class="titre-doc">Livre de paie — {{ $periode->libelleMois() }}{{ $periode->statut === 'brouillon' ? ' (projet)' : '' }}</h2>
<table class="donnees"><thead><tr><th>Matricule</th><th>Agent</th><th>Classif.</th><th>Service</th><th class="num">Jours</th>@foreach($cols as $c)<th class="num">{{ $c }}</th>@endforeach<th class="num">Charges hôpital</th><th class="num">Coût total</th></tr></thead><tbody>
@foreach($groupes as $nom => $g)<tr><td colspan="13" style="font-weight: bold; background: #f5f8fc">{{ $nom }} ({{ $g->count() }})</td></tr>
@foreach($g as $b)<tr><td>{{ $b->agent?->matricule }}</td><td>{{ $b->agent?->nom_complet }}</td><td>{{ \Illuminate\Support\Str::before((string) $b->grade_libelle, ' — ') }}</td><td>{{ $b->service?->nom }}</td><td class="num">{{ (int) $b->jours_payes }}</td>@foreach(array_keys($cols) as $k)<td class="num">{{ $M::ouTiret($b->{$k}) }}</td>@endforeach<td class="num">{{ $M::ouTiret($b->chargesPatronales()) }}</td><td class="num">{{ $M::ouTiret($b->coutTotal()) }}</td></tr>@endforeach
<tr class="total-row"><td colspan="5">Sous-total {{ $nom }}</td>@foreach(array_keys($cols) as $k)<td class="num">{{ $M::ouTiret($g->sum($k)) }}</td>@endforeach<td class="num">{{ $M::ouTiret($g->sum(fn ($b) => $b->chargesPatronales())) }}</td><td class="num">{{ $M::ouTiret($g->sum(fn ($b) => $b->coutTotal())) }}</td></tr>@endforeach
<tr class="total-row"><td colspan="5">Total général ({{ $bulletins->count() }} agents)</td>@foreach(array_keys($cols) as $k)<td class="num">{{ $M::ouTiret($bulletins->sum($k)) }}</td>@endforeach<td class="num">{{ $M::ouTiret($bulletins->sum(fn ($b) => $b->chargesPatronales())) }}</td><td class="num">{{ $M::ouTiret($bulletins->sum(fn ($b) => $b->coutTotal())) }}</td></tr></tbody></table>
<div class="signature"><div class="cadre"><div class="ligne">Préparé par</div></div><div class="cadre"><div class="ligne">La direction</div></div></div>
@endsection
