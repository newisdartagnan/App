@extends('layouts.app')
@section('title', 'Production')
@section('content')
@include('compta._onglets')
@php $M = \App\Support\Montant::class; $t = $totaux; $part = fn ($v) => $t['net'] > 0 ? $M::pourcent($v / $t['net'] * 100).' de la production' : null; @endphp
<x-periode :du="$du" :au="$au">
    <input type="hidden" name="axe" value="{{ $axe }}">
    <div><label for="pr-acte" class="block text-xs text-gray-600 mb-1">Prestation</label><select id="pr-acte" name="acte" class="min-h-[44px] border rounded-lg px-3 bg-white"><option value="">Toutes</option>@foreach(\App\Services\ProductionService::ACTES as $k => $v)<option value="{{ $k }}" @selected($acte === $k)>{{ $v }}</option>@endforeach</select></div>
</x-periode>

<div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5 mb-4">
    <x-chiffre libelle="Production nette" :valeur="$M::fc($t['net'])" :note="$t['factures'].' factures, '.$t['patients'].' patients'" />
    <x-chiffre libelle="Assurances" puce="assurance" :valeur="$M::fc($t['assurance'])" :note="$part($t['assurance'])" />
    <x-chiffre libelle="Ticket modérateur" puce="ticket" :valeur="$M::fc($t['ticket'])" :note="$part($t['ticket'])" />
    <x-chiffre libelle="Patients payants" puce="payant" :valeur="$M::fc($t['payant'])" :note="$part($t['payant'])" />
    <x-chiffre libelle="Avoirs et remises" :valeur="$M::fc($t['avoirs'])" :note="'déduits des '.$M::fc($t['brut']).' facturés'" />
</div>

<x-carte :nu="true">
    <x-slot:titre>Détail</x-slot:titre>
    <x-slot:actions>
        @foreach(\App\Services\ProductionService::AXES as $k => $v)
        <a href="{{ request()->fullUrlWithQuery(['axe' => $k, 'format' => null]) }}" class="min-h-[36px] inline-flex items-center px-2 rounded {{ $axe === $k ? 'bg-blue-100 text-blue-800 font-semibold' : 'text-blue-700 hover:bg-blue-50' }}">{{ $v }}</a>
        @endforeach
        <a href="{{ request()->fullUrlWithQuery(['format' => 'csv']) }}" class="min-h-[36px] inline-flex items-center px-3 rounded border">⬇ Excel (CSV)</a>
    </x-slot:actions>
    <div class="px-4 pb-2"><x-legende /></div>
    @if($lignes->isEmpty())<x-vide>Aucune prestation facturée sur cette période.</x-vide>@else
    @php $max = $lignes->max('net') ?: 1; @endphp
    <table class="dpi-tableau">
        <thead><tr><th>{{ \App\Services\ProductionService::AXES[$axe] }}</th><th class="w-48">Partage</th><th class="num">Actes</th><th class="num">Assurances</th><th class="num">Ticket modérateur</th><th class="num">Patients payants</th><th class="num">Avoirs</th><th class="num">Net (FC)</th><th class="num">Part</th></tr></thead>
        <tbody>
        @foreach($lignes as $l)
        <tr><td>{{ $l->libelle }}</td><td class="align-middle"><x-repartition :ligne="$l" :max="$max" /></td><td class="num">{{ $M::nombre($l->actes) }}</td><td class="num">@nb($l->assurance)</td><td class="num">@nb($l->ticket)</td><td class="num">@nb($l->payant)</td><td class="num text-gray-500">@nb($l->avoirs)</td><td class="num font-semibold">@nb($l->net)</td><td class="num">{{ $M::pourcent($l->part) }}</td></tr>
        @endforeach
        </tbody>
        <tfoot><tr><td>Total</td><td></td><td class="num">{{ $M::nombre($lignes->sum('actes')) }}</td><td class="num">@nb($lignes->sum('assurance'))</td><td class="num">@nb($lignes->sum('ticket'))</td><td class="num">@nb($lignes->sum('payant'))</td><td class="num">@nb($lignes->sum('avoirs'))</td><td class="num">@nb($lignes->sum('net'))</td><td></td></tr></tfoot>
    </table>
    @endif
</x-carte>
<p class="text-sm text-gray-500">Produire n'est pas encaisser : sur cette période, @fc($encaisse['recettes']) sont entrés en caisse, y compris pour des factures plus anciennes. Une facture en dollars compte au taux de son émission.</p>
@endsection
