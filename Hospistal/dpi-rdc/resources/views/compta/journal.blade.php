@extends('layouts.app')
@section('title', 'Journal comptable')
@section('content')
@include('compta._onglets')
@php $M = \App\Support\Montant::class; $J = \App\Support\PlanComptable::JOURNAUX; @endphp
<x-periode :du="$du" :au="$au">
    <div><label for="jo-j" class="block text-xs text-gray-600 mb-1">Journal</label><select id="jo-j" name="journal" class="min-h-[44px] border rounded-lg px-3 bg-white"><option value="">Tous</option>@foreach($J as $k => $v)<option value="{{ $k }}" @selected($journal === $k)>{{ $v }}</option>@endforeach</select></div>
    <label class="min-h-[44px] inline-flex items-center gap-2 text-sm"><input type="checkbox" name="statut" value="brouillon" @checked(request('statut') === 'brouillon')> Brouillons seulement</label>
</x-periode>
@include('compta._fraicheur')
<div class="flex flex-wrap gap-2 mb-3 dpi-sans-impression">
    @if($peutEcrire)<x-bouton :lien="route('compta.ecritures.create')">⊕ Nouvelle écriture</x-bouton>@endif
    <x-bouton genre="clair" :lien="request()->fullUrlWithQuery(['format' => 'csv'])">⬇ Excel (CSV)</x-bouton>
</div>
<x-carte :nu="true">
    @if($ecritures->isEmpty())<x-vide>Aucune écriture sur cette période.</x-vide>@else
    <table class="dpi-tableau">
        <thead><tr><th>Date</th><th>Écriture</th><th>Compte</th><th>Libellé</th><th class="num">Débit</th><th class="num">Crédit</th></tr></thead>
        @foreach($ecritures as $e)
        <tbody class="border-t-2 border-gray-200">
            @foreach($e->lignes->sortBy(fn ($l) => (float) $l->debit > 0 ? 0 : 1)->values() as $i => $l)
            <tr><td>@if($i === 0){{ $e->date_ecriture->format('d/m/Y') }}@endif</td>
                <td>@if($i === 0)<a href="{{ route('compta.ecritures.show', $e) }}" class="text-blue-700 hover:underline font-mono text-xs">{{ $e->numero }}</a><div class="text-xs text-gray-500">{{ $J[$e->journal] ?? $e->journal }}</div>@if(! $e->est_automatique && $e->statut === 'brouillon')<x-etat ton="ambre">brouillon</x-etat>@endif @endif</td>
                <td><span class="font-mono">{{ $l->compte }}</span> <span class="text-gray-500">{{ $l->compteComptable?->libelle }}</span></td><td>{{ $l->libelle ?: $e->libelle }}</td><td class="num">{{ (float) $l->debit ? $M::nombre($l->debit, 2) : '' }}</td><td class="num">{{ (float) $l->credit ? $M::nombre($l->credit, 2) : '' }}</td></tr>
            @endforeach
        </tbody>
        @endforeach
    </table>
    <div class="px-4 py-3 border-t">{{ $ecritures->links() }}</div>
    @endif
</x-carte>
@endsection
