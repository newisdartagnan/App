@extends('print.layout')
@section('title', 'Relevé — '.$assurance->nom)
@section('service', 'Comptabilité — recouvrement')
@section('contenu')
@php $M = \App\Support\Montant::class; $ouverts = $bordereaux->filter(fn ($b) => $b->resteDu() > 0.009); @endphp
<h2 class="titre-doc">Relevé de compte — {{ $assurance->nom }}</h2>
<p class="bloc">Situation arrêtée au {{ now()->format('d/m/Y') }}.</p>
<table class="donnees"><thead><tr><th>Bordereau</th><th>Période</th><th>Dépôt</th><th>Échéance</th><th class="num">Montant</th><th class="num">Réglé</th><th class="num">Reste dû</th></tr></thead><tbody>
@forelse($ouverts as $b)<tr><td>{{ $b->numero }}</td><td>{{ $b->periode_debut?->format('d/m/Y') }} – {{ $b->periode_fin?->format('d/m/Y') }}</td><td>{{ $b->date_depot?->format('d/m/Y') ?? '—' }}</td><td class="{{ $b->echeance()->lt(today()) ? 'anormal' : '' }}">{{ $b->echeance()->format('d/m/Y') }}</td><td class="num">{{ $M::nombre($b->montant_total, 2) }} {{ $b->devise }}</td><td class="num">{{ $M::nombre($b->montant_regle, 2) }}</td><td class="num">{{ $M::nombre($b->resteDu(), 2) }} {{ $b->devise }}</td></tr>@empty<tr><td colspan="7">Aucun bordereau en attente de règlement.</td></tr>@endforelse
<tr class="total-row"><td colspan="6">Total dû, en francs congolais — dont échu {{ $M::fc($ligne?->echu) }}</td><td class="num">{{ $M::fc($ligne?->bordereaux_du) }}</td></tr></tbody></table>
<p class="bloc" style="margin-top: 14px">Nous vous prions de bien vouloir régler les montants échus, et de nous signaler toute différence avec vos livres.</p>
<div class="signature"><div class="cadre"></div><div class="cadre"><div class="ligne">Le service comptable</div></div></div>
@endsection
