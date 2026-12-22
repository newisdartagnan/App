@extends('layouts.app')
@section('title', 'Budget '.$annee)
@section('content')
@include('finance._onglets')
@php
    $M = \App\Support\Montant::class;
    $peutValider = auth()->user()->can('finance.valider') || auth()->user()->hasAnyRole(['super_admin', 'directeur']);
    $prevu = $lignes->sum('prevu'); $consomme = $lignes->sum('realise') + $lignes->sum('engage');
    $etats = ['depasse' => ['rouge', 'dépassé'], 'trop_vite' => ['ambre', 'va trop vite'], 'non_budgete' => ['ambre', 'sans budget'], 'normal' => ['vert', 'normal'], 'vide' => ['gris', '–']];
    $moisCourts = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
@endphp
<form method="GET" class="flex items-end gap-2 mb-4 dpi-sans-impression"><div><label for="bu-an" class="block text-xs text-gray-600 mb-1">Année</label><input id="bu-an" type="number" name="annee" value="{{ $annee }}" min="2020" max="2100" class="w-28 min-h-[44px] border rounded-lg px-3 bg-white"></div><x-bouton genre="clair">Afficher</x-bouton></form>

<div class="grid gap-3 grid-cols-2 lg:grid-cols-4 mb-4">
    <x-chiffre libelle="Budget de dépenses" :valeur="$M::fc($prevu)" />
    <x-chiffre libelle="Payé" :valeur="$M::fc($lignes->sum('realise'))" :note="$prevu > 0 ? $M::pourcent($lignes->sum('realise') / $prevu * 100).' du budget' : null" />
    <x-chiffre libelle="Engagé, pas encore payé" :valeur="$M::fc($lignes->sum('engage'))" note="dépenses approuvées" />
    <x-chiffre libelle="Reste disponible" :valeur="$M::fc($prevu - $consomme)" :ton="$prevu - $consomme < 0 ? 'alerte' : 'bon'" />
</div>

<form method="POST" action="{{ route('finance.budget.store') }}">
    @csrf <input type="hidden" name="annee" value="{{ $annee }}">
    <x-carte titre="Dépenses par rubrique" :aide="$annee === now()->year ? 'Une rubrique « va trop vite » quand elle consomme plus que la part de l\'année écoulée ('.$M::pourcent(now()->dayOfYear / now()->daysInYear * 100).').' : null" :nu="true">
        <table class="dpi-tableau">
            <thead><tr><th>Rubrique</th><th class="num">Prévu (FC)</th><th class="num">Payé</th><th class="num">Engagé</th><th class="num">Disponible</th><th class="w-40">Consommé</th><th>État</th></tr></thead>
            <tbody>
            @foreach($lignes as $l)
                <tr>
                    <td>{{ $l->rubrique->libelle }} <span class="text-xs text-gray-400 font-mono">{{ $l->rubrique->code }}</span></td>
                    <td class="num">@if($peutValider)<label class="sr-only" for="bp-{{ $l->rubrique->id }}">Prévu, {{ $l->rubrique->libelle }}</label><input id="bp-{{ $l->rubrique->id }}" name="prevus[{{ $l->rubrique->id }}]" type="number" step="1" min="0" value="{{ $l->prevu ?: '' }}" class="w-36 min-h-[36px] border rounded px-2 text-right bg-white">@else{{ $M::ouTiret($l->prevu) }}@endif</td>
                    <td class="num">@nb($l->realise)</td><td class="num">@nb($l->engage)</td>
                    <td class="num {{ $l->prevu > 0 && $l->disponible < 0 ? 'text-red-700 font-semibold' : '' }}">{{ $l->prevu > 0 ? $M::nombre($l->disponible) : '–' }}</td>
                    <td>@if($l->taux_consomme !== null)<div class="flex items-center gap-2"><div class="flex-1 h-2 bg-gray-100 rounded overflow-hidden"><div class="h-2 {{ $l->etat === 'depasse' ? 'bg-red-600' : 'bg-blue-700' }}" style="width: {{ min(100, $l->taux_consomme) }}%"></div></div><span class="text-xs tabular-nums">{{ $M::pourcent($l->taux_consomme) }}</span></div>@endif</td>
                    <td><x-etat :ton="$etats[$l->etat][0]">{{ $etats[$l->etat][1] }}</x-etat></td>
                </tr>
            @endforeach
            </tbody>
            <tfoot><tr><td>Total</td><td class="num">@nb($prevu)</td><td class="num">@nb($lignes->sum('realise'))</td><td class="num">@nb($lignes->sum('engage'))</td><td class="num">@nb($prevu - $consomme)</td><td></td><td></td></tr></tfoot>
        </table>
        @if($peutValider)<div class="px-4 py-3 border-t dpi-sans-impression"><x-bouton>Enregistrer le budget</x-bouton></div>@endif
    </x-carte>
</form>

<x-carte titre="Comment l'argent est parti, mois par mois" :nu="true">
    @if($parMois->isEmpty())<x-vide>Aucune dépense payée en {{ $annee }}.</x-vide>@else
    <table class="dpi-tableau"><thead><tr><th>Rubrique</th>@foreach($moisCourts as $m)<th class="num">{{ $m }}</th>@endforeach<th class="num">Total</th></tr></thead><tbody>
    @foreach($lignes->filter(fn ($l) => isset($parMois[$l->rubrique->id])) as $l)<tr><td>{{ $l->rubrique->libelle }}</td>@for($m = 1; $m <= 12; $m++)<td class="num">@nb($parMois[$l->rubrique->id][$m] ?? 0)</td>@endfor<td class="num font-semibold">@nb(array_sum($parMois[$l->rubrique->id]))</td></tr>@endforeach
    </tbody><tfoot><tr><td>Total</td>@for($m = 1; $m <= 12; $m++)<td class="num">@nb($parMois->sum(fn ($r) => $r[$m] ?? 0))</td>@endfor<td class="num">@nb($parMois->sum(fn ($r) => array_sum($r)))</td></tr></tfoot></table>
    @endif
</x-carte>

<div class="grid lg:grid-cols-2 gap-4 items-start">
    <x-carte titre="Dépenses par service" :nu="true">@if($parService->isEmpty())<x-vide>Aucune dépense payée.</x-vide>@else<table class="dpi-tableau"><tbody>@foreach($parService as $s)<tr><td>{{ $s->service }}</td><td class="num">{{ $s->nombre }} dépense(s)</td><td class="num font-semibold">@fc($s->total)</td></tr>@endforeach</tbody></table>@endif</x-carte>
    <form method="POST" action="{{ route('finance.budget.recettes') }}">@csrf <input type="hidden" name="annee" value="{{ $annee }}">
        <x-carte titre="Objectifs de production" aide="Ce qu'on attend de chaque prestation, et ce qui a été facturé." :nu="true"><table class="dpi-tableau"><thead><tr><th>Prestation</th><th class="num">Objectif (FC)</th><th class="num">Produit</th><th class="num">Atteint</th></tr></thead><tbody>
        @foreach($recettes as $r)<tr><td>{{ $r->libelle }}</td><td class="num">@if($peutValider)<label class="sr-only" for="rc-{{ $r->type }}">Objectif, {{ $r->libelle }}</label><input id="rc-{{ $r->type }}" name="recettes[{{ $r->type }}]" type="number" min="0" step="1" value="{{ $r->prevu ?: '' }}" class="w-32 min-h-[36px] border rounded px-2 text-right bg-white">@else{{ $M::ouTiret($r->prevu) }}@endif</td><td class="num">@nb($r->produit)</td><td class="num">{{ $M::pourcent($r->taux) }}</td></tr>@endforeach
        </tbody><tfoot><tr><td>Total</td><td class="num">@nb($recettes->sum('prevu'))</td><td class="num">@nb($recettes->sum('produit'))</td><td></td></tr></tfoot></table>@if($peutValider)<div class="px-4 py-3 border-t dpi-sans-impression"><x-bouton>Enregistrer les objectifs</x-bouton></div>@endif</x-carte>
    </form>
</div>
@if($peutValider)
<details class="bg-white rounded-xl shadow p-4 mt-4 dpi-sans-impression">
    <summary class="font-semibold text-blue-700 cursor-pointer">⊕ Ajouter une rubrique de dépense</summary>
    <form method="POST" action="{{ route('finance.rubriques.store') }}" class="mt-3 grid md:grid-cols-4 gap-3 items-end">@csrf
        <x-champ nom="code" libelle="Code" requis /><x-champ nom="libelle" libelle="Libellé" requis /><x-champ nom="nature" libelle="Nature" :options="\App\Models\RubriqueDepense::NATURES" requis /><x-bouton>Ajouter</x-bouton>
    </form>
</details>
@endif
@endsection
