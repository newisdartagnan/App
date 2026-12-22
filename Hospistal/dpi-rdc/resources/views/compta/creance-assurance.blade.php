@extends('layouts.app')
@section('title', 'Compte de '.$assurance->nom)
@section('content')
@include('compta._onglets')
@php $M = \App\Support\Montant::class; @endphp
<div class="flex flex-wrap items-center justify-between gap-2 mb-3"><h3 class="text-xl font-bold">{{ $assurance->nom }}</h3><x-bouton genre="clair" :lien="route('compta.creances.assurance', [$assurance, 'imprimer' => 1])" target="_blank">🖨 Relevé de compte</x-bouton></div>
<div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4 mb-4">
    <x-chiffre libelle="Total dû" :valeur="$M::fc($ligne?->total)" />
    <x-chiffre libelle="Échu" :valeur="$M::fc($ligne?->echu)" :ton="($ligne?->echu ?? 0) > 0 ? 'alerte' : ''" :note="($ligne?->retard_max ?? 0) > 0 ? $ligne->retard_max.' jours de retard au plus' : null" />
    <x-chiffre libelle="Pas encore facturé" :valeur="$M::fc($ligne?->a_facturer)" :note="$nonFacture ? $nonFacture->factures.' facture(s), depuis le '.\Illuminate\Support\Carbon::parse($nonFacture->plus_ancienne)->format('d/m/Y') : null" />
    <x-chiffre libelle="Risque de perte estimé" :valeur="$M::fc($ligne?->provision)" />
</div>
<x-carte titre="Bordereaux" :nu="true">
    @if($bordereaux->isEmpty())<x-vide>Aucun bordereau n'a encore été émis pour cette assurance.</x-vide>@else
    <table class="dpi-tableau"><thead><tr><th>N°</th><th>Période</th><th>Dépôt</th><th>Échéance</th><th class="num">Montant</th><th class="num">Réglé</th><th class="num">Reste</th></tr></thead><tbody>
    @foreach($bordereaux as $b)
    @php $reste = $b->resteDu(); $ech = $b->echeance(); @endphp
    <tr><td><a href="{{ route('conventions.show', $b) }}" class="text-blue-700 hover:underline font-mono text-xs">{{ $b->numero }}</a></td><td>{{ $b->periode_debut?->format('d/m/Y') }} – {{ $b->periode_fin?->format('d/m/Y') }}</td><td>{{ $b->date_depot?->format('d/m/Y') ?? 'pas déposé' }}</td>
        <td>{{ $ech->format('d/m/Y') }} @if($reste > 0.009 && $ech->lt(today()))<x-etat ton="rouge">échu</x-etat>@endif</td><td class="num">{{ $M::nombre($b->montant_total, 2) }} {{ $b->devise }}</td><td class="num">{{ $M::nombre($b->montant_regle, 2) }}</td><td class="num font-semibold">{{ $M::nombre($reste, 2) }}</td></tr>
    @endforeach</tbody></table>
    @endif
</x-carte>
<x-carte titre="Règlements reçus" :nu="true">
    @if($reglements->isEmpty())<x-vide>Aucun règlement reçu.</x-vide>@else
    <table class="dpi-tableau"><thead><tr><th>Date</th><th>Bordereau</th><th>Mode</th><th>Référence</th><th class="num">Montant</th></tr></thead><tbody>@foreach($reglements as $r)<tr><td>{{ $r->date_reglement->format('d/m/Y') }}</td><td class="font-mono text-xs">{{ $r->factureConvention?->numero }}</td><td>{{ \App\Models\CompteTresorerie::MODES[$r->mode_paiement] ?? $r->mode_paiement }}</td><td>{{ $r->reference }}</td><td class="num">{{ $M::nombre($r->montant, 2) }} {{ $r->factureConvention?->devise }}</td></tr>@endforeach</tbody></table>
    @endif
</x-carte>
@endsection
