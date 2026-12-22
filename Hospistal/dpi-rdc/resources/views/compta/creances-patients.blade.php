@extends('layouts.app')
@section('title', 'Dettes des patients')
@section('content')
@include('compta._onglets')
@php $M = \App\Support\Montant::class; @endphp
<form method="GET" class="flex flex-wrap items-end gap-2 mb-4">
    <div><label for="cp-q" class="block text-xs text-gray-600 mb-1">Patient ou n° de dossier</label><input id="cp-q" name="recherche" type="search" value="{{ $filtres['recherche'] }}" class="min-h-[44px] border rounded-lg px-3 bg-white"></div>
    <div><label for="cp-n" class="block text-xs text-gray-600 mb-1">Nature</label><select id="cp-n" name="nature" class="min-h-[44px] border rounded-lg px-3 bg-white"><option value="">Toutes les dettes</option><option value="ticket" @selected($filtres['nature'] === 'ticket')>Ticket modérateur</option><option value="payant" @selected($filtres['nature'] === 'payant')>Patients payants</option></select></div>
    <div><label for="cp-t" class="block text-xs text-gray-600 mb-1">Ancienneté</label><select id="cp-t" name="tranche" class="min-h-[44px] border rounded-lg px-3 bg-white"><option value="">Toutes</option><option value="echu" @selected($filtres['tranche'] === 'echu')>Échues</option>@foreach($tranches as $k => $v)<option value="{{ $k }}" @selected($filtres['tranche'] === $k)>{{ $v }}</option>@endforeach</select></div>
    <x-bouton genre="clair">Filtrer</x-bouton>
    <x-bouton genre="clair" :lien="request()->fullUrlWithQuery(['format' => 'csv'])">⬇ Excel (CSV)</x-bouton>
</form>
<x-carte :nu="true">
    @if($lignes->isEmpty())<x-vide>Aucun patient ne correspond : personne ne doit d'argent dans ce filtre.</x-vide>@else
    <table class="dpi-tableau">
        <thead><tr><th>Patient</th><th class="num">Factures</th><th>Plus ancienne</th><th class="num">Ticket modérateur</th><th class="num">Patient payant</th><th class="num">Échu</th><th class="num">Total (FC)</th><th>Engagement</th></tr></thead>
        <tbody>
        @foreach($lignes as $l)
        <tr><td><a href="{{ route('compta.creances.patient', $l->patient_id) }}" class="text-blue-700 hover:underline font-medium">{{ $l->patient?->nom_complet }}</a><div class="text-xs text-gray-500">{{ $l->patient?->dossier_number }}@if($l->patient?->telephone) · {{ $l->patient->telephone }}@endif</div></td>
            <td class="num">{{ $l->factures }}</td><td>{{ \Illuminate\Support\Carbon::parse($l->plus_ancienne)->format('d/m/Y') }}@if($l->retard > 0)<div class="text-xs {{ $l->retard > 90 ? 'text-red-700' : 'text-gray-500' }}">{{ $l->retard }} j de retard</div>@endif</td>
            <td class="num">@nb($l->ticket)</td><td class="num">@nb($l->payant)</td><td class="num {{ $l->echu > 0 ? 'text-red-700' : '' }}">@nb($l->echu)</td><td class="num font-semibold">@nb($l->total)</td>
            <td>@if($l->engagement)<x-etat :ton="$l->engagement->en_retard > 0 ? 'rouge' : 'vert'">{{ $l->engagement->en_retard > 0 ? 'échéance manquée' : 'suivi' }}</x-etat>@else<span class="text-gray-400">–</span>@endif</td></tr>
        @endforeach
        </tbody>
    </table>
    <div class="px-4 py-3 border-t">{{ $lignes->links() }}</div>
    @endif
</x-carte>
@endsection
