@extends('print.layout')
@section('title', 'Déclarations '.$periode->mois)
@section('service', 'Cotisations et impôts sur salaires')
@section('contenu')
@php $M = \App\Support\Montant::class; $s = fn ($k) => $bulletins->sum($k); $t = $periode->parametres; @endphp
<style>table.donnees td, table.donnees th { padding: 4px 6px; font-size: 11px; }</style>
<h2 class="titre-doc">Cotisations et impôts à verser — {{ $periode->libelleMois() }}</h2>
<table class="donnees bloc"><thead><tr><th>Organisme</th><th class="num">Base</th><th>Taux</th><th class="num">À verser</th></tr></thead><tbody>
<tr><td>CNSS — part des agents</td><td class="num">{{ $M::nombre($s('base_cnss')) }}</td><td>{{ $M::pourcent($t['cnss_agent']) }}</td><td class="num">{{ $M::nombre($s('cnss_agent')) }}</td></tr><tr><td>CNSS — part de l'hôpital</td><td class="num">{{ $M::nombre($s('base_cnss')) }}</td><td>{{ $M::pourcent($t['cnss_patronale']) }}</td><td class="num">{{ $M::nombre($s('cnss_patronale')) }}</td></tr><tr class="total-row"><td colspan="3">Total CNSS</td><td class="num">{{ $M::nombre($s('cnss_agent') + $s('cnss_patronale')) }}</td></tr>
<tr><td>DGI — IPR</td><td class="num">{{ $M::nombre($s('base_imposable')) }}</td><td>barème</td><td class="num">{{ $M::nombre($s('ipr')) }}</td></tr><tr><td>INPP</td><td class="num">{{ $M::nombre($s('base_cnss')) }}</td><td>{{ $M::pourcent($t['inpp']) }}</td><td class="num">{{ $M::nombre($s('inpp')) }}</td></tr><tr><td>ONEM</td><td class="num">{{ $M::nombre($s('base_cnss')) }}</td><td>{{ $M::pourcent($t['onem']) }}</td><td class="num">{{ $M::nombre($s('onem')) }}</td></tr></tbody></table>
<p class="no-print"><a href="{{ request()->fullUrlWithQuery(['format' => 'csv']) }}">⬇ Détail Excel (CSV)</a></p>
<table class="donnees"><thead><tr><th>Agent</th><th>N° CNSS</th><th class="num">Base CNSS</th><th class="num">Part agent</th><th class="num">Part hôpital</th><th class="num">Imposable</th><th class="num">IPR</th></tr></thead><tbody>@foreach($bulletins as $b)<tr><td>{{ $b->agent?->nom_complet }}</td><td>{{ $b->agent?->numero_cnss ?: 'manquant' }}</td>@foreach(['base_cnss', 'cnss_agent', 'cnss_patronale', 'base_imposable', 'ipr'] as $k)<td class="num">{{ $M::ouTiret($b->{$k}) }}</td>@endforeach</tr>@endforeach</tbody></table>
<div class="signature"><div class="cadre"></div><div class="cadre"><div class="ligne">Pour l'hôpital</div></div></div>
@endsection
