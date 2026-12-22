@extends('layouts.app')
@section('title', 'Trésorerie à venir')
@section('content')
@include('finance._onglets')
@php
    $M = \App\Support\Montant::class; $creux = $lignes->first(fn ($l) => $l->solde < 0);
    $entrees = ['guichet' => 'Guichet et acomptes', 'assurances' => 'Assurances, à échéance', 'engagements' => 'Engagements des patients'];
    $sorties = ['approuvees' => 'Dépenses déjà approuvées', 'fournisseurs' => 'Fournisseurs du dépôt', 'paie' => 'Paie et cotisations', 'courantes' => 'Dépenses courantes'];
@endphp
<div class="grid gap-3 sm:grid-cols-3 mb-4">
    <x-chiffre libelle="En caisse et en banque aujourd'hui" :valeur="$M::fc($depart)" />
    <x-chiffre :libelle="'Attendu fin '.$lignes->last()->mois" :valeur="$M::fc($lignes->last()->solde)" :ton="$lignes->last()->solde < 0 ? 'alerte' : ''" />
    <x-chiffre libelle="Point le plus bas" :valeur="$M::fc($lignes->min('solde'))" :ton="$lignes->min('solde') < 0 ? 'alerte' : ''" :note="$lignes->sortBy('solde')->first()->mois" />
</div>
@if($creux)<p class="bg-red-50 border border-red-200 text-red-800 rounded-lg px-4 py-3 mb-4 text-sm">⚠ À ce rythme, l'argent manque en {{ $creux->mois }} : il faudrait trouver {{ $M::fc(-$creux->solde) }} — encaisser les créances échues ou décaler des dépenses.</p>@endif
<x-carte titre="Six prochains mois" :nu="true">
    <table class="dpi-tableau"><thead><tr><th></th>@foreach($lignes as $l)<th class="num">{{ $l->mois }}</th>@endforeach</tr></thead><tbody>
    <tr><td class="font-semibold text-green-700">Entrées attendues</td>@foreach($lignes as $l)<td class="num font-semibold text-green-700">@nb($l->total_entrees)</td>@endforeach</tr>
    @foreach($entrees as $k => $v)<tr><td class="!pl-6 text-gray-600">{{ $v }}</td>@foreach($lignes as $l)<td class="num text-gray-600">@nb($l->entrees[$k])</td>@endforeach</tr>@endforeach
    <tr><td class="font-semibold text-red-700">Sorties prévues</td>@foreach($lignes as $l)<td class="num font-semibold text-red-700">@nb($l->total_sorties)</td>@endforeach</tr>
    @foreach($sorties as $k => $v)<tr><td class="!pl-6 text-gray-600">{{ $v }}</td>@foreach($lignes as $l)<td class="num text-gray-600">@nb($l->sorties[$k])</td>@endforeach</tr>@endforeach
    </tbody><tfoot><tr><td>Solde en fin de mois</td>@foreach($lignes as $l)<td class="num {{ $l->solde < 0 ? 'text-red-700' : '' }}">@nb($l->solde)</td>@endforeach</tr></tfoot></table>
</x-carte>
<p class="text-sm text-gray-500">Le guichet suit sa moyenne des 90 derniers jours ({{ $M::fc($guichet_jour) }} par jour), les dépenses courantes aussi ({{ $M::fc($courant_jour) }} par jour). Les assurances comptent à l'échéance de leurs bordereaux, moins la part qu'on craint de perdre. {{ $paie ? 'La paie reprend celle de '.$paie->libelleMois().'.' : 'Aucune paie validée : les salaires ne sont pas comptés.' }}</p>
@endsection
