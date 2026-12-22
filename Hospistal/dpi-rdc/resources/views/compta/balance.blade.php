@extends('layouts.app')
@section('title', 'Balance générale')
@section('content')
@include('compta._onglets')
@php $M = \App\Support\Montant::class; @endphp
<x-periode :du="$du" :au="$au" />
@include('compta._fraicheur')
<x-carte :titre="'Balance du '.\Illuminate\Support\Carbon::parse($du)->format('d/m/Y').' au '.\Illuminate\Support\Carbon::parse($au)->format('d/m/Y').($provisoire ? ' — provisoire' : '')" :nu="true">
    <x-slot:actions><x-bouton petit genre="clair" :lien="request()->fullUrlWithQuery(['format' => 'csv'])">⬇ Excel (CSV)</x-bouton><x-bouton petit genre="clair" type="button" onclick="window.print()">🖨 Imprimer</x-bouton></x-slot:actions>
    @if($comptes->isEmpty())<x-vide>Aucun mouvement. Mettez les livres à jour pour les remplir.</x-vide>@else
    <table class="dpi-tableau"><thead><tr><th>Compte</th><th>Intitulé</th><th class="num">Solde de départ</th><th class="num">Débit</th><th class="num">Crédit</th><th class="num">Solde débiteur</th><th class="num">Solde créditeur</th></tr></thead>
    @foreach($comptes->groupBy('classe') as $classe => $groupe)
    <tbody><tr><td colspan="7" class="font-semibold text-gray-600">Classe {{ $classe }} — {{ \App\Support\PlanComptable::CLASSES[$classe] ?? '' }}</td></tr>
    @foreach($groupe as $c)<tr><td class="font-mono"><a href="{{ route('compta.grand-livre', ['compte' => $c->compte, 'du' => $du, 'au' => $au]) }}" class="text-blue-700 hover:underline">{{ $c->compte }}</a></td><td>{{ $c->libelle }}</td><td class="num">{{ abs($c->ouverture) < 0.5 ? '–' : $M::nombre(abs($c->ouverture)).($c->ouverture < 0 ? ' C' : ' D') }}</td><td class="num">@nb($c->debit)</td><td class="num">@nb($c->credit)</td><td class="num">@nb($c->solde_debiteur)</td><td class="num">@nb($c->solde_crediteur)</td></tr>@endforeach</tbody>
    @endforeach
    <tfoot><tr><td colspan="3">Total</td>@foreach(['debit', 'credit', 'solde_debiteur', 'solde_crediteur'] as $k)<td class="num">@nb($comptes->sum($k))</td>@endforeach</tr></tfoot></table>
    @endif
</x-carte>
@endsection
