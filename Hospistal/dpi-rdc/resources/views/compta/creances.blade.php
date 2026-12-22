@extends('layouts.app')
@section('title', 'Créances')
@section('content')
@include('compta._onglets')
@php $M = \App\Support\Montant::class; $t = $synthese['total']; $lignes = $synthese['lignes']; @endphp
<div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4 mb-4">
    <x-chiffre libelle="Total dû à l'hôpital" :valeur="$M::fc($t['total'])" note="aujourd'hui" />
    <x-chiffre libelle="Dont échu" :valeur="$M::fc($t['echu'])" :ton="$t['echu'] > 0 ? 'alerte' : ''" :note="$t['total'] > 0 ? $M::pourcent($t['echu'] / $t['total'] * 100).' du total' : null" />
    <x-chiffre libelle="Risque de perte estimé" :valeur="$M::fc($t['provision'])" ton="attention" note="selon l'ancienneté, règles plus bas" />
    <x-chiffre libelle="Jamais réclamé aux assurances" :valeur="$M::fc($lignes['a_facturer']['total'])" :ton="$lignes['a_facturer']['total'] > 0 ? 'attention' : ''" note="parts à mettre sur un bordereau" />
</div>

<x-carte titre="Qui doit, et depuis quand" :nu="true">
    <table class="dpi-tableau">
        <thead><tr><th>Débiteur</th><th class="num">Factures</th>@foreach($tranches as $v)<th class="num">{{ $v }}</th>@endforeach<th class="num">Échu</th><th class="num">Total (FC)</th></tr></thead>
        <tbody>
        @foreach($lignes as $k => $l)
        <tr><td>@if($k === 'ticket' || $k === 'payant')<a href="{{ route('compta.creances.patients', ['nature' => $k]) }}" class="text-blue-700 hover:underline">{{ $l['libelle'] }}</a>@else{{ $l['libelle'] }}@endif</td>
            <td class="num">{{ $M::nombre($l['nombre']) }}</td>@include('compta._tranches', ['ligne' => $l])<td class="num {{ $l['echu'] > 0 ? 'font-semibold text-red-700' : '' }}">@nb($l['echu'])</td><td class="num font-semibold">@nb($l['total'])</td></tr>
        @endforeach
        </tbody>
        <tfoot><tr><td>Total</td><td class="num">{{ $M::nombre($t['nombre']) }}</td>@include('compta._tranches', ['ligne' => $t])<td class="num">@nb($t['echu'])</td><td class="num">@nb($t['total'])</td></tr></tfoot>
    </table>
</x-carte>

<x-carte titre="Par assurance et convention" aide="L'échéance court depuis le dépôt du bordereau, selon le délai du contrat." :nu="true">
    <x-slot:actions><a href="{{ route('recouvrement.index') }}" class="text-blue-700 hover:underline">Relances et rejets →</a></x-slot:actions>
    @if($assurances->isEmpty())<x-vide>Aucune assurance ne doit d'argent à l'hôpital.</x-vide>@else
    <table class="dpi-tableau">
        <thead><tr><th>Assurance</th>@foreach($tranches as $v)<th class="num">{{ $v }}</th>@endforeach<th class="num">Échu</th><th class="num">Pas encore facturé</th><th class="num">Total (FC)</th></tr></thead>
        <tbody>
        @foreach($assurances as $a)
        <tr><td><a href="{{ route('compta.creances.assurance', $a->assurance) }}" class="text-blue-700 hover:underline">{{ $a->assurance->nom }}</a>@if($a->retard_max > 0)<div class="text-xs text-gray-500">{{ $a->retard_max }} jours de retard au plus</div>@endif</td>
            @include('compta._tranches', ['ligne' => (array) $a])<td class="num {{ $a->echu > 0 ? 'font-semibold text-red-700' : '' }}">@nb($a->echu)</td><td class="num">@nb($a->a_facturer)</td><td class="num font-semibold">@nb($a->total)</td></tr>
        @endforeach
        </tbody>
    </table>
    @endif
</x-carte>

@if($peutRegler)
<details class="bg-white rounded-xl shadow p-4">
    <summary class="font-semibold text-blue-700 cursor-pointer">Règles : quand une facture est échue, et ce qu'on craint de perdre</summary>
    <form method="POST" action="{{ route('compta.creances.regler') }}" class="mt-3">@csrf
        <div class="grid gap-3 sm:grid-cols-3 lg:grid-cols-6 items-start">
            <x-champ nom="delai" libelle="Délai laissé au patient (jours)" type="number" min="0" max="180" :valeur="$delai" requis aide="0 : dû le jour même." />
            @foreach($tranches as $k => $v)<x-champ nom="provisions[{{ $k }}]" libelle="{{ $v }} : perte (%)" type="number" min="0" max="100" step="1" :valeur="$provisions[$k]" requis />@endforeach
        </div>
        <x-bouton class="mt-3">Enregistrer</x-bouton>
    </form>
</details>
@endif
@endsection
