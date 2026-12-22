@extends('print.layout')
@section('title', 'Paiement des salaires '.$periode->mois)
@section('service', 'Paiement des salaires')
@section('contenu')
@php $M = \App\Support\Montant::class; $especes = $mode === 'especes'; $n = 0; @endphp
<h2 class="titre-doc">{{ $especes ? 'Liste d\'émargement' : ($mode === 'virement' ? 'Ordre de virement' : 'Paiements par mobile money') }} — {{ $periode->libelleMois() }}</h2>
@unless($especes)<p class="no-print"><a href="{{ request()->fullUrlWithQuery(['format' => 'csv']) }}">⬇ Fichier Excel (CSV) pour la banque ou l'opérateur</a></p>@endunless
<table class="donnees"><thead><tr><th>N°</th><th>Matricule</th><th>Agent</th><th>{{ $especes ? 'Catégorie' : 'Compte ou numéro' }}</th><th class="num">Net à payer</th>@if($especes)<th style="width: 24%">Signature</th>@endif</tr></thead><tbody>
@forelse($bulletins as $b)<tr @if($especes) style="height: 34px" @endif><td>{{ ++$n }}</td><td>{{ $b->agent?->matricule }}</td><td>{{ $b->agent?->nom_complet }}</td><td>{{ $especes ? $b->categorie_libelle : ($b->coordonnees_paiement ?: 'à compléter') }}</td><td class="num">{{ $b->netLisible() }}</td>@if($especes)<td></td>@endif</tr>@empty<tr><td colspan="6">Aucun agent n'est payé de cette façon.</td></tr>@endforelse
@foreach($bulletins->groupBy('devise') as $devise => $g)<tr class="total-row"><td colspan="4">Total{{ $devise === 'CDF' ? '' : ' en '.mb_strtolower($g->first()->monnaie()) }}</td><td class="num">{{ $devise === 'CDF' ? $M::fc($g->sum('net')) : $M::nombre($g->sum('net_devise'), 2)."\u{00A0}".$devise }}</td>@if($especes)<td></td>@endif</tr>@endforeach</tbody></table>
<div class="signature"><div class="cadre"><div class="ligne">Le caissier ou le comptable</div></div><div class="cadre"><div class="ligne">La direction</div></div></div>
@endsection
