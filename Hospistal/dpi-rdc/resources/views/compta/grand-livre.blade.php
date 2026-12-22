@extends('layouts.app')
@section('title', 'Grand livre — '.$compte->numero)
@section('content')
@include('compta._onglets')
@php $M = \App\Support\Montant::class; $mv = $livre['mouvements']; @endphp
<x-periode :du="$du" :au="$au">
    <div><label for="gl-c" class="block text-xs text-gray-600 mb-1">Compte</label><select id="gl-c" name="compte" class="min-h-[44px] max-w-xs border rounded-lg px-3 bg-white">@foreach($comptes as $c)<option value="{{ $c->numero }}" @selected($c->numero === $compte->numero)>{{ $c->numero }} — {{ $c->libelle }}</option>@endforeach</select></div>
</x-periode>
<x-carte :titre="$compte->numero.' — '.$compte->libelle" :nu="true">
    <x-slot:actions><x-bouton petit genre="clair" :lien="request()->fullUrlWithQuery(['format' => 'csv'])">⬇ Excel (CSV)</x-bouton></x-slot:actions>
    <table class="dpi-tableau"><thead><tr><th>Date</th><th>Écriture</th><th>Libellé</th><th class="num">Débit</th><th class="num">Crédit</th><th class="num">Solde</th></tr></thead><tbody>
    @if($mv->onFirstPage())<tr class="total"><td colspan="5">Solde au {{ \Illuminate\Support\Carbon::parse($du)->format('d/m/Y') }}</td><td class="num">{{ $M::nombre(abs($livre['ouverture']), 2) }} {{ $livre['ouverture'] < 0 ? 'C' : 'D' }}</td></tr>@endif
    @forelse($mv as $m)<tr><td>{{ \Illuminate\Support\Carbon::parse($m->date_ecriture)->format('d/m/Y') }}</td><td><a href="{{ route('compta.ecritures.show', $m->ecriture_id) }}" class="text-blue-700 hover:underline font-mono text-xs">{{ $m->numero }}</a></td><td>{{ $m->libelle ?: $m->entete }}@if($m->tiers_id && isset($tiers[$m->tiers_id]))<div class="text-xs text-gray-500">{{ $tiers[$m->tiers_id] }}</div>@endif</td><td class="num">{{ (float) $m->debit ? $M::nombre($m->debit, 2) : '' }}</td><td class="num">{{ (float) $m->credit ? $M::nombre($m->credit, 2) : '' }}</td><td class="num">{{ $M::nombre(abs($m->solde), 2) }} {{ $m->solde < 0 ? 'C' : 'D' }}</td></tr>
    @empty<tr><td colspan="6" class="text-center text-gray-500">Aucun mouvement sur cette période.</td></tr>@endforelse
    </tbody></table>
    <div class="px-4 py-3 border-t">{{ $mv->links() }}</div>
</x-carte>
<p class="text-sm text-gray-500">D : solde débiteur. C : solde créditeur.</p>
@endsection
