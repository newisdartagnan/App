@extends('layouts.app')
@section('title', 'Contrôles comptables')
@section('content')
@include('compta._onglets')
@php $M = \App\Support\Montant::class; $ecarts = $controles->filter(fn ($c) => abs($c->ecart) >= 1)->count(); @endphp
@include('compta._fraicheur')
<p class="rounded-lg border px-4 py-3 mb-4 text-sm {{ $ecarts ? 'bg-amber-50 border-amber-200 text-amber-800' : 'bg-green-50 border-green-200 text-green-800' }}">{{ $ecarts ? $ecarts.' solde(s) des livres ne correspondent pas au terrain. Mettez d\'abord les livres à jour ; un écart qui reste vient d\'une écriture manuelle ou d\'une pièce corrigée après la clôture.' : 'Les livres et le terrain disent la même chose.' }}</p>
<x-carte :nu="true"><table class="dpi-tableau"><thead><tr><th>Contrôle</th><th class="num">Dans les livres</th><th class="num">Sur le terrain</th><th class="num">Écart</th></tr></thead><tbody>
@foreach($controles as $c)<tr><td>{{ $c->libelle }}<div class="text-xs text-gray-500">{{ $c->explication }}</div></td><td class="num">{{ $M::nombre($c->livres) }}</td><td class="num">{{ $M::nombre($c->terrain) }}</td><td class="num">@if(abs($c->ecart) < 1)<span class="text-green-700">✓ aucun</span>@else<span class="text-red-700 font-semibold">{{ $M::nombre($c->ecart) }}</span>@endif</td></tr>@endforeach
</tbody></table></x-carte>
@endsection
