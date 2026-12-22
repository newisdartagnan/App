@extends('layouts.app')
@section('title', 'Dettes fournisseurs')
@section('content')
@include('compta._onglets')
@php $M = \App\Support\Montant::class; $echu = $dettes->where('retard', '>', 0)->sum('reste_cdf'); $semaine = $dettes->filter(fn ($d) => $d->retard <= 0 && $d->retard > -8)->sum('reste_cdf'); @endphp
<div class="grid gap-3 sm:grid-cols-3 mb-4">
    <x-chiffre libelle="Total à payer aux fournisseurs" :valeur="$M::fc($dettes->sum('reste_cdf'))" :note="$dettes->count().' réception(s)'" />
    <x-chiffre libelle="Échéance dépassée" :valeur="$M::fc($echu)" :ton="$echu > 0 ? 'alerte' : ''" />
    <x-chiffre libelle="À payer dans les 7 jours" :valeur="$M::fc($semaine)" />
</div>
<x-carte titre="Par fournisseur" :nu="true">
    @if($parFournisseur->isEmpty())<x-vide>Aucune dette : toutes les réceptions sont payées.</x-vide>@else
    <table class="dpi-tableau"><thead><tr><th>Fournisseur</th><th class="num">Réceptions</th>@foreach($tranches as $v)<th class="num">{{ $v }}</th>@endforeach<th class="num">Total (FC)</th></tr></thead><tbody>
    @foreach($parFournisseur as $f)<tr><td>{{ $f->fournisseur?->nom ?? 'Sans fournisseur' }}</td><td class="num">{{ $f->nombre }}</td>@foreach(array_keys($tranches) as $t)<td class="num {{ $t !== 'non_echu' && ($f->tranches[$t] ?? 0) > 0 ? 'text-red-700' : '' }}">@nb($f->tranches[$t] ?? 0)</td>@endforeach<td class="num font-semibold">@nb($f->total)</td></tr>@endforeach
    </tbody></table>@endif
</x-carte>
@if($dettes->isNotEmpty())
<x-carte titre="Échéancier" aide="De la plus en retard à la plus lointaine." :nu="true">
    <table class="dpi-tableau"><thead><tr><th>Réception</th><th>Fournisseur</th><th>Reçue le</th><th>À payer avant le</th><th class="num">Reste</th><th class="num">En francs</th><th></th></tr></thead><tbody>
    @foreach($dettes as $d)<tr><td><a href="{{ route('grand-depot.receptions.show', $d->reception) }}" class="text-blue-700 hover:underline font-mono text-xs">{{ $d->reception->numero }}</a></td><td>{{ $d->fournisseur?->nom ?? '—' }}</td><td>{{ $d->reception->date_reception->format('d/m/Y') }}</td><td>{{ $d->echeance->format('d/m/Y') }} @if($d->retard > 0)<x-etat ton="rouge">{{ $d->retard }} j de retard</x-etat>@endif</td><td class="num">{{ $M::nombre($d->reste, 2) }} {{ $d->reception->devise }}</td><td class="num">@nb($d->reste_cdf)</td>
        <td>@if($d->en_paiement > 0)<x-etat ton="bleu">paiement en cours</x-etat>@elseif(auth()->user()->can('finance.depense') || auth()->user()->hasAnyRole(['super_admin', 'directeur']))<a href="{{ route('finance.depenses.create', ['reception' => $d->reception->id]) }}" class="text-blue-700 hover:underline">Préparer le paiement</a>@endif</td></tr>@endforeach
    </tbody></table>
</x-carte>
@endif
@if($fournisseurs->isNotEmpty())
<details class="bg-white rounded-xl shadow p-4"><summary class="font-semibold text-blue-700 cursor-pointer">Délais de paiement convenus</summary>
    <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-3 mt-3">@foreach($fournisseurs as $f)<form method="POST" action="{{ route('compta.fournisseurs.delai', $f) }}" class="flex items-end gap-2">@csrf<div class="flex-1"><label for="df-{{ $f->id }}" class="block text-sm mb-1">{{ $f->nom }}</label><input id="df-{{ $f->id }}" type="number" name="delai_paiement_jours" min="0" max="365" value="{{ $f->delai_paiement_jours }}" class="w-full min-h-[44px] border rounded-lg px-3 bg-white"></div><span class="pb-3 text-sm text-gray-500">jours</span><x-bouton genre="clair">OK</x-bouton></form>@endforeach</div>
</details>
@endif
@endsection
