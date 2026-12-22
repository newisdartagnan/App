@extends('layouts.app')
@section('title', 'Dette de '.$patient->nom_complet)
@section('content')
@include('compta._onglets')
@php
    $M = \App\Support\Montant::class; $total = $factures->sum('solde');
    $u = auth()->user(); $peut = $u->hasAnyRole(['super_admin', 'directeur']) || $u->can('facture.annuler') || $u->can('compta.ecrire');
@endphp
<div class="flex flex-wrap items-baseline justify-between gap-2 mb-3"><h3 class="text-xl font-bold">{{ $patient->nom_complet }} <span class="text-sm font-normal text-gray-500">{{ $patient->dossier_number }}@if($patient->telephone) · {{ $patient->telephone }}@endif</span></h3><p class="text-xl font-bold {{ $total > 0 ? 'text-red-700' : 'text-green-700' }}">{{ $total > 0 ? 'Doit '.$M::fc($total) : 'Ne doit rien' }}</p></div>
<x-carte titre="Factures ouvertes" :nu="true">
    @if($factures->isEmpty())<x-vide>Toutes les factures sont payées.</x-vide>@else
    <table class="dpi-tableau">
        <thead><tr><th>Facture</th><th>Date</th><th>Nature</th><th class="num">Part du patient</th><th class="num">Reste dû (FC)</th><th>Retard</th></tr></thead>
        <tbody>@foreach($factures as $f)<tr><td><a href="{{ route('caisse.show', $f->facture_id) }}" class="text-blue-700 hover:underline font-mono text-xs">{{ $f->numero_facture }}</a></td><td>{{ \Illuminate\Support\Carbon::parse($f->date_facture)->format('d/m/Y') }}</td><td>{{ $f->assure ? 'Ticket modérateur'.($f->assurance_nom ? ' ('.$f->assurance_nom.')' : '') : 'Patient payant' }}</td><td class="num">@nb($f->part_patient)</td><td class="num font-semibold">@nb($f->solde)</td><td>{{ $f->retard > 0 ? $f->retard.' jours' : 'pas échue' }}</td></tr>@endforeach</tbody>
        <tfoot><tr><td colspan="4">Total</td><td class="num">@nb($total)</td><td></td></tr></tfoot>
    </table>
    @endif
</x-carte>
@foreach($engagements as $e)
<x-carte :titre="'Engagement '.$e->numero.' du '.$e->date_engagement->format('d/m/Y')">
    <x-slot:actions>
        <x-bouton petit genre="clair" :lien="route('compta.engagements.imprimer', $e)" target="_blank">🖨 Imprimer</x-bouton>
        @if($peut && $e->statut === 'en_cours')<form method="POST" action="{{ route('compta.engagements.annuler', $e) }}">@csrf<x-bouton petit genre="danger" onclick="return confirm('Annuler cet engagement ? La dette reste due.')">Annuler</x-bouton></form>@endif
    </x-slot:actions>
    <p class="text-sm mb-2">@fc($e->montant_cdf) promis, @fc($e->verse) versés, reste @fc($e->reste).
        @if($e->statut === 'annule')<x-etat>annulé</x-etat>@elseif($e->reste <= 0)<x-etat ton="vert">tenu</x-etat>@elseif($e->en_retard > 0)<x-etat ton="rouge">{{ $M::fc($e->en_retard) }} en retard</x-etat>@endif
        @if($e->garant_nom)<span class="text-gray-500">Garant : {{ $e->garant_nom }} {{ $e->garant_telephone }}</span>@endif</p>
    <ol class="flex flex-wrap gap-2 text-sm">@foreach($e->suivi as $s)<li class="border rounded-lg px-3 py-1 {{ $s->etat === 'en_retard' ? 'border-red-300 text-red-700' : '' }}">{{ $s->date->format('d/m/Y') }} — @fc($s->montant) {{ ['payee' => '✓ payé', 'en_retard' => '— manqué', 'a_venir' => ''][$s->etat] }}</li>@endforeach</ol>
</x-carte>
@endforeach
@if($peut && $total > 0 && $engagements->where('statut', 'en_cours')->where('reste', '>', 0)->isEmpty())
<x-carte titre="Faire signer un engagement de paiement" aide="Le patient reconnaît sa dette et promet de la payer en plusieurs fois.">
    <form method="POST" action="{{ route('compta.engagements.store', $patient) }}">@csrf
        <div class="grid gap-3 sm:grid-cols-3">
            <x-champ nom="montant" libelle="Montant (FC)" type="number" min="1" step="any" :valeur="round($total)" requis />
            <x-champ nom="nombre" libelle="Nombre de mensualités" type="number" min="1" max="24" valeur="3" requis />
            <x-champ nom="premiere" libelle="Première échéance" type="date" :valeur="now()->addDays(15)" requis />
            <x-champ nom="garant_nom" libelle="Garant" /><x-champ nom="garant_telephone" libelle="Téléphone du garant" /><x-champ nom="observations" libelle="Observations" />
        </div>
        <x-bouton class="mt-3">Enregistrer l'engagement</x-bouton>
    </form>
</x-carte>
@endif
@endsection
