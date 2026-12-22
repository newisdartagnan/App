@extends('layouts.app')
@section('title', 'Écriture '.$ecriture->numero)
@section('content')
@include('compta._onglets')
@php $M = \App\Support\Montant::class; $e = $ecriture; @endphp
<div class="flex flex-wrap items-start justify-between gap-2 mb-3">
    <div><h3 class="text-xl font-bold">{{ $e->libelle }}</h3><p class="text-sm text-gray-600">{{ $e->numero }} · {{ \App\Support\PlanComptable::JOURNAUX[$e->journal] ?? $e->journal }} · {{ $e->date_ecriture->format('d/m/Y') }}@if($e->piece) · pièce {{ $e->piece }}@endif</p>
        <p class="text-sm mt-1">@if($e->statut === 'validee')<x-etat ton="vert">définitive</x-etat>@elseif($e->est_automatique)<x-etat ton="bleu">automatique, provisoire</x-etat>@else<x-etat ton="ambre">brouillon</x-etat>@endif
            @if($e->saisiePar)<span class="text-gray-500">saisie par {{ $e->saisiePar->nom_complet }}</span>@endif @if($e->valideePar)<span class="text-gray-500">, validée par {{ $e->valideePar->nom_complet }} le {{ $e->validee_at?->format('d/m/Y') }}</span>@endif</p>
        @if($e->extourneDe)<p class="text-sm">Extourne de <a class="text-blue-700 hover:underline" href="{{ route('compta.ecritures.show', $e->extourneDe) }}">{{ $e->extourneDe->numero }}</a></p>@endif
        @if($extournee)<p class="text-sm">Annulée par <a class="text-blue-700 hover:underline" href="{{ route('compta.ecritures.show', $extournee) }}">{{ $extournee->numero }}</a></p>@endif</div>
    @if($peutEcrire && ! $e->est_automatique)
    <div class="flex flex-wrap gap-2 dpi-sans-impression">
        @if($e->statut === 'brouillon')
        <form method="POST" action="{{ route('compta.ecritures.valider', $e) }}">@csrf<x-bouton genre="vert">✓ Valider</x-bouton></form>
        <x-bouton genre="clair" :lien="route('compta.ecritures.edit', $e)">Modifier</x-bouton>
        <form method="POST" action="{{ route('compta.ecritures.destroy', $e) }}">@csrf @method('DELETE')<x-bouton genre="danger" onclick="return confirm('Supprimer ce brouillon ?')">Supprimer</x-bouton></form>
        @elseif(! $extournee)
        <form method="POST" action="{{ route('compta.ecritures.extourner', $e) }}">@csrf<x-bouton genre="danger" onclick="return confirm('Passer une écriture inverse à la date du jour ?')">Extourner</x-bouton></form>
        @endif
    </div>
    @endif
</div>
<x-carte :nu="true"><table class="dpi-tableau"><thead><tr><th>Compte</th><th>Libellé</th><th class="num">Débit</th><th class="num">Crédit</th></tr></thead><tbody>
@foreach($e->lignes as $l)<tr><td><a href="{{ route('compta.grand-livre', ['compte' => $l->compte]) }}" class="text-blue-700 hover:underline font-mono">{{ $l->compte }}</a> {{ $l->compteComptable?->libelle }}</td><td>{{ $l->libelle }}</td><td class="num">{{ (float) $l->debit ? $M::nombre($l->debit, 2) : '' }}</td><td class="num">{{ (float) $l->credit ? $M::nombre($l->credit, 2) : '' }}</td></tr>@endforeach
</tbody><tfoot><tr><td colspan="2">Total</td><td class="num">{{ $M::nombre($e->lignes->sum('debit'), 2) }}</td><td class="num">{{ $M::nombre($e->lignes->sum('credit'), 2) }}</td></tr></tfoot></table></x-carte>
@if($e->est_automatique)<p class="text-sm text-gray-500">Cette écriture vient d'une pièce de l'application. Pour la corriger, corrigez la pièce : la facture, la dépense ou la paie.</p>@endif
@endsection
