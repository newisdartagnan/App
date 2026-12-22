@extends('layouts.app')
@section('title', 'Dossiers')
@section('content')
@php
    $S = \App\Services\StatistiqueService::class; $C = \Illuminate\Support\Carbon::class;
    $date = fn ($d) => $d ? $C::parse($d)->format('d/m/Y H:i') : '—';
    $titre = ['entrees' => 'Passages', 'sorties' => 'Séjours terminés', 'presents' => 'Patients hospitalisés', 'oublies' => 'Hospitalisés sans sortie notée', 'labo' => 'Bons d\'analyse', 'imagerie' => 'Examens d\'imagerie'][$quoi];
    $quand = match ($quoi) { 'presents' => 'la nuit du '.$C::parse($jour)->locale('fr')->isoFormat('D MMMM YYYY'), 'oublies' => 'depuis plus de '.$S::SEJOUR_OUBLIE.' jours', default => $p->texte() };
@endphp
<p class="mb-2 dpi-sans-impression"><a href="{{ $retour }}" class="text-blue-700 hover:underline">← Retour aux graphiques</a></p>
<h2 class="text-2xl font-bold text-gray-800">{{ $titre }}</h2>
<p class="text-gray-700 mb-4"><strong>{{ \App\Support\Montant::nombre($lignes->total()) }}</strong> dossier(s) {{ $quand }}@if($criteres->isNotEmpty()) · {{ $criteres->implode(' · ') }}@endif</p>

<x-carte :nu="true">
    @if($lignes->isEmpty())<x-vide>Aucun dossier ne répond à ces critères.</x-vide>@else
    <table class="dpi-tableau">
        <thead><tr><th>Patient</th><th>Dossier</th><th>{{ $examens ? 'Prescrit le' : 'Arrivée' }}</th>@if($examens)<th>Bon</th><th>Résultat</th><th>Étape</th>@else<th>Passage</th><th>Service</th><th>Sortie</th>@endif</tr></thead>
        <tbody>
        @foreach($lignes as $l)
        <tr>
            <td><a href="{{ route('patients.show', $l->patient_id) }}" class="text-blue-700 hover:underline">{{ $l->patient }}</a></td>
            <td class="whitespace-nowrap text-gray-600">{{ $l->dossier_number }}</td>
            <td class="whitespace-nowrap">{{ $date($l->date) }}</td>
            @if($examens)
            <td class="whitespace-nowrap">{{ $l->numero_bon }} @if($l->urgence)<x-etat ton="rouge">urgent</x-etat>@endif</td>
            <td class="whitespace-nowrap">{{ $date($l->date_resultat) }}</td>
            <td>{{ $S::ETAPES_EXAMEN[$l->statut] ?? $l->statut }}</td>
            @else
            <td>{{ $S::TYPES_PASSAGE[$l->type] ?? $l->type }}</td>
            <td>{{ $l->service ?? '—' }}</td>
            <td class="whitespace-nowrap">@if($l->date_sortie){{ $date($l->date_sortie) }}@if($l->mode_sortie)<span class="block text-xs text-gray-500">{{ \App\Models\Visit::MODES_SORTIE[$l->mode_sortie] ?? '' }}</span>@endif @else<x-etat ton="bleu">en cours</x-etat>@endif</td>
            @endif
        </tr>
        @endforeach
        </tbody>
    </table>
    @endif
</x-carte>
{{ $lignes->links() }}
@endsection
