@extends('layouts.app')
@section('title', 'Comptabilité')
@section('content')
@include('compta._onglets')
@php
    $M = \App\Support\Montant::class;
    $evolution = $precedent['net'] > 0 ? round(($production['net'] - $precedent['net']) / $precedent['net'] * 100, 1) : null;
    $total = $creances['total'];
    $nomMois = $mois->locale('fr')->translatedFormat('F Y');
@endphp
<form method="GET" class="flex flex-wrap items-end gap-2 mb-4 dpi-sans-impression">
    <div><label for="ta-mois" class="block text-xs text-gray-600 mb-1">Mois</label><input id="ta-mois" type="month" name="mois" value="{{ $mois->format('Y-m') }}" class="min-h-[44px] border rounded-lg px-3 bg-white"></div>
    <x-bouton genre="clair">Afficher</x-bouton>
</form>
@foreach($alertes as [$message, $lien])
<p class="bg-amber-50 border border-amber-200 text-amber-800 rounded-lg px-4 py-2 mb-2 text-sm">⚠ {{ $message }} @if($lien)<a href="{{ $lien }}" class="underline font-semibold">Voir</a>@endif</p>
@endforeach

<div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4 mb-4">
    <x-chiffre libelle="Production de {{ $nomMois }}" :valeur="$M::fc($production['net'])" :lien="route('compta.production', ['du' => $mois->toDateString(), 'au' => $mois->copy()->endOfMonth()->toDateString()])"
        :note="$evolution === null ? $production['factures'].' factures' : (($evolution >= 0 ? '+' : '').$M::pourcent($evolution).($mois->isCurrentMonth() ? ' sur les mêmes jours du mois précédent' : ' par rapport au mois précédent'))" />
    <x-chiffre libelle="Encaissé" :valeur="$M::fc($resultat['recettes'])" ton="bon" note="guichet, acomptes et assurances" />
    <x-chiffre libelle="Dépensé" :valeur="$M::fc($resultat['depenses'])" note="dépenses payées dans le mois" />
    <x-chiffre libelle="Reste du mois" :valeur="$M::fc($resultat['resultat'])" :ton="$resultat['resultat'] < 0 ? 'alerte' : 'bon'" note="encaissé moins dépensé" />
</div>

<div class="grid lg:grid-cols-3 gap-4 items-start">
    <x-carte titre="Production des douze derniers mois" aide="Ce qui a été facturé, net des avoirs, et par qui c'est dû." class="lg:col-span-2">
        @include('compta._tendance')
    </x-carte>
    <x-carte titre="Ce qu'on nous doit" aide="À ce jour">
        <x-slot:actions><a href="{{ route('compta.creances') }}" class="text-blue-700 hover:underline">Détail →</a></x-slot:actions>
        <p class="text-2xl font-bold">@fc($total['total'])</p>
        <p class="text-sm {{ $total['echu'] > 0 ? 'text-red-700 font-semibold' : 'text-gray-500' }} mb-3">dont @fc($total['echu']) échus</p>
        <table class="dpi-tableau">
            @foreach($creances['lignes'] as $l)
            <tr><td class="!px-0">{{ $l['libelle'] }}</td><td class="num !px-0">@nb($l['total'])</td></tr>
            @endforeach
        </table>
    </x-carte>
</div>

<div class="grid lg:grid-cols-2 gap-4 items-start">
    <x-carte titre="Production par service" aide="{{ ucfirst($nomMois) }}">
        <x-slot:actions><a href="{{ route('compta.production', ['du' => $mois->toDateString(), 'au' => $mois->copy()->endOfMonth()->toDateString()]) }}" class="text-blue-700 hover:underline">Tout voir →</a></x-slot:actions>
        @php $max = $services->max('net') ?: 1; @endphp
        @forelse($services as $s)
        <div class="py-1.5"><div class="flex justify-between text-sm mb-1"><span>{{ $s->libelle }}</span><span class="tabular-nums">@fc($s->net)</span></div><x-repartition :ligne="$s" :max="$max" /></div>
        @empty<p class="text-sm text-gray-500">Aucune production ce mois-ci.</p>@endforelse
    </x-carte>
    <div>
        <x-carte titre="Ce que nous devons">
            <table class="dpi-tableau">
                <tr><td class="!px-0"><a href="{{ route('compta.fournisseurs') }}" class="text-blue-700 hover:underline">Fournisseurs du dépôt</a></td><td class="num !px-0">@fc($fournisseurs->sum('reste_cdf'))</td></tr>
                <tr><td class="!px-0">dont échus</td><td class="num !px-0 {{ $fournisseurs->where('retard', '>', 0)->isNotEmpty() ? 'text-red-700 font-semibold' : '' }}">@fc($fournisseurs->where('retard', '>', 0)->sum('reste_cdf'))</td></tr>
                @if($livres)<tr><td class="!px-0">Paie de {{ $nomMois }}</td><td class="num !px-0">@if($paie)@fc($paie->total_net) <span class="text-xs text-gray-500">{{ mb_strtolower(\App\Models\PeriodePaie::STATUTS[$paie->statut]) }}</span>@else pas préparée @endif</td></tr>@endif
            </table>
        </x-carte>
        @if($livres)
        <x-carte titre="Trésorerie" aide="À ce jour">
            <x-slot:actions><a href="{{ route('finance.previsions') }}" class="text-blue-700 hover:underline">Prévisions →</a></x-slot:actions>
            <table class="dpi-tableau">
                @foreach($tresorerie as $c)<tr><td class="!px-0">{{ $c->compte->nom }}</td><td class="num !px-0 {{ $c->solde < 0 ? 'text-red-700' : '' }}">@fc($c->solde)</td></tr>@endforeach
                <tr class="total"><td class="!px-0">Total</td><td class="num !px-0">@fc($tresorerie->sum('solde'))</td></tr>
            </table>
        </x-carte>
        @endif
        <x-carte titre="Budget {{ $mois->year }} à surveiller">
            <x-slot:actions><a href="{{ route('finance.budget', ['annee' => $mois->year]) }}" class="text-blue-700 hover:underline">Budget →</a></x-slot:actions>
            @forelse($budget as $b)
            <p class="flex justify-between gap-2 text-sm py-1"><span>{{ $b->rubrique->libelle }}</span>
                <x-etat :ton="$b->etat === 'depasse' ? 'rouge' : 'ambre'">{{ ['depasse' => 'dépassé : '.$M::pourcent($b->taux_consomme), 'trop_vite' => 'va trop vite : '.$M::pourcent($b->taux_consomme), 'non_budgete' => 'dépensé sans budget'][$b->etat] }}</x-etat></p>
            @empty<p class="text-sm text-gray-500">Rien d'anormal.</p>@endforelse
        </x-carte>
    </div>
</div>
@endsection
