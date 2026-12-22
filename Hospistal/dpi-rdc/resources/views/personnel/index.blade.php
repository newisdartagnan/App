@extends('layouts.app')
@section('title', 'Personnel')
@section('content')
@include('personnel._onglets')
<div class="grid gap-3 grid-cols-2 lg:grid-cols-4 mb-4">
    <x-chiffre libelle="Agents" :valeur="$effectifs['total']" :note="$effectifs['actifs'].' en service'" />
    <x-chiffre libelle="Absents aujourd'hui" :valeur="$effectifs['absents']" />
    <x-chiffre libelle="Demandes à décider" :valeur="$effectifs['a_decider']" :ton="$effectifs['a_decider'] ? 'attention' : ''" :lien="$peutGerer ? route('personnel.absences') : null" />
    <x-chiffre libelle="Contrats à renouveler" :valeur="$contrats->count()" :ton="$contrats->isNotEmpty() ? 'attention' : ''" note="finis, ou à moins de 60 jours" />
</div>
@if($sansFiche > 0)
<div class="bg-blue-50 border border-blue-200 text-blue-800 rounded-lg px-4 py-3 mb-4 text-sm flex flex-wrap items-center justify-between gap-2"><span>{{ $sansFiche }} compte(s) de l'application n'ont pas encore de fiche d'agent.</span><form method="POST" action="{{ route('personnel.importer') }}">@csrf<x-bouton petit>Ouvrir leurs fiches</x-bouton></form></div>
@endif
@if($contrats->isNotEmpty())
<details class="bg-white rounded-xl shadow p-4 mb-4" @if(request('vue') === 'contrats') open @endif><summary class="font-semibold cursor-pointer">Contrats qui arrivent à terme</summary><table class="dpi-tableau mt-2"><tbody>@foreach($contrats as $c)<tr><td><a href="{{ route('personnel.show', $c->agent) }}" class="text-blue-700 hover:underline">{{ $c->agent->nom_complet }}</a> <span class="text-gray-500">{{ $c->agent->categorie?->libelle }}</span></td><td>{{ \App\Models\ContratAgent::TYPES[$c->type] ?? $c->type }}</td><td>{{ $c->date_fin->isPast() ? 'fini depuis le' : 'finit le' }} {{ $c->date_fin->format('d/m/Y') }}</td></tr>@endforeach</tbody></table></details>
@endif
<form method="GET" class="flex flex-wrap items-end gap-2 mb-4">
    <div><label for="pi-q" class="block text-xs text-gray-600 mb-1">Nom, matricule ou fonction</label><input id="pi-q" name="recherche" type="search" value="{{ $filtres['recherche'] }}" class="min-h-[44px] border rounded-lg px-3 bg-white"></div>
    <div><label for="pi-c" class="block text-xs text-gray-600 mb-1">Catégorie</label><select id="pi-c" name="categorie" class="min-h-[44px] border rounded-lg px-3 bg-white"><option value="">Toutes</option>@foreach($categories as $c)<option value="{{ $c->id }}" @selected($filtres['categorie'] === $c->id)>{{ $c->libelle }}</option>@endforeach</select></div>
    <div><label for="pi-g" class="block text-xs text-gray-600 mb-1">Classification</label><select id="pi-g" name="grade" class="min-h-[44px] border rounded-lg px-3 bg-white"><option value="">Toutes</option>@foreach($grades as $g)<option value="{{ $g->id }}" @selected($filtres['grade'] === $g->id)>{{ $g->intitule() }}</option>@endforeach<option value="aucune" @selected($filtres['grade'] === 'aucune')>Sans classification</option></select></div>
    <div><label for="pi-s" class="block text-xs text-gray-600 mb-1">Service</label><select id="pi-s" name="service" class="min-h-[44px] border rounded-lg px-3 bg-white"><option value="">Tous</option>@foreach($services as $s)<option value="{{ $s->id }}" @selected($filtres['service'] === $s->id)>{{ $s->nom }}</option>@endforeach</select></div>
    <div><label for="pi-st" class="block text-xs text-gray-600 mb-1">Statut</label><select id="pi-st" name="statut" class="min-h-[44px] border rounded-lg px-3 bg-white"><option value="">Présents</option>@foreach(\App\Models\Agent::STATUTS as $k => $v)<option value="{{ $k }}" @selected($filtres['statut'] === $k)>{{ $v }}</option>@endforeach</select></div>
    <x-bouton genre="clair">Filtrer</x-bouton><x-bouton genre="clair" :lien="request()->fullUrlWithQuery(['format' => 'csv'])">⬇ Excel (CSV)</x-bouton>
    @if($peutGerer)<x-bouton :lien="route('personnel.create')">⊕ Nouvel agent</x-bouton>@endif
</form>
<div class="grid lg:grid-cols-4 gap-4 items-start">
    <x-carte class="lg:col-span-3" :nu="true">
        @if($agents->isEmpty())<x-vide>Aucun agent dans ce filtre.</x-vide>@else
        <table class="dpi-tableau"><thead><tr>@if($peutGerer)<th class="w-8"><input type="checkbox" aria-label="Cocher toute la page" onclick="document.querySelectorAll('[data-agent]').forEach(c => c.checked = this.checked)"></th>@endif<th>Agent</th><th>Catégorie</th><th>Classification</th><th>Service</th><th>Embauche</th><th>Paiement</th><th>Statut</th></tr></thead><tbody>
        @foreach($agents as $a)<tr>@if($peutGerer)<td><input type="checkbox" data-agent form="classer" name="agents[]" value="{{ $a->id }}" aria-label="Cocher {{ $a->nom_complet }}"></td>@endif<td><a href="{{ route('personnel.show', $a) }}" class="text-blue-700 hover:underline font-medium">{{ $a->nom_complet }}</a><div class="text-xs text-gray-500">{{ $a->matricule }}@if($a->fonction) · {{ $a->fonction }}@endif</div></td><td>{{ $a->categorie?->libelle ?? 'à définir' }}</td><td>{{ $a->grade?->code ?? '–' }}</td><td>{{ $a->service?->nom ?? '–' }}</td><td>{{ $a->date_embauche?->format('d/m/Y') ?? '–' }}</td><td>{{ \App\Models\Agent::MODES_PAIEMENT[$a->mode_paiement] ?? $a->mode_paiement }}</td><td><x-etat :ton="['actif' => 'vert', 'suspendu' => 'ambre'][$a->statut] ?? 'gris'">{{ \App\Models\Agent::STATUTS[$a->statut] }}</x-etat></td></tr>@endforeach
        </tbody></table>
        @if($peutGerer)<form id="classer" method="POST" action="{{ route('personnel.classer') }}" class="px-4 py-3 border-t flex flex-wrap items-end gap-2">@csrf<div><label for="pi-cl" class="block text-xs text-gray-600 mb-1">Classer les agents cochés</label><select id="pi-cl" name="grade_agent_id" required class="min-h-[44px] border rounded-lg px-3 bg-white"><option value="">Choisir…</option>@foreach($grades->where('est_actif', true) as $g)<option value="{{ $g->id }}">{{ $g->intitule() }}</option>@endforeach<option value="aucune">Retirer la classification</option></select></div><x-bouton genre="clair">Classer</x-bouton></form>@endif
        <div class="px-4 py-3 border-t">{{ $agents->links() }}</div>@endif
    </x-carte>
    <x-carte titre="Par catégorie">@forelse($parCategorie as $c)<p class="flex justify-between text-sm py-1"><a href="{{ route('personnel.index', ['categorie' => $c->id]) }}" class="text-blue-700 hover:underline">{{ $c->libelle }}</a><span class="tabular-nums">{{ $c->agents_count }}</span></p>@empty<p class="text-sm text-gray-500">Aucun agent enregistré.</p>@endforelse</x-carte>
</div>
@endsection
