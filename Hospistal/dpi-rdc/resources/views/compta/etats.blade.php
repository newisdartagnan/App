@extends('layouts.app')
@section('title', 'Résultat et bilan')
@section('content')
@include('compta._onglets')
@php $M = \App\Support\Montant::class; $f = fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('d/m/Y'); $e = $etats; @endphp
<x-periode :du="$du" :au="$au"><x-bouton genre="clair" :lien="request()->fullUrlWithQuery(['imprimer' => 1])" target="_blank">🖨 Imprimer</x-bouton></x-periode>
@if($provisoire)<p class="bg-blue-50 border border-blue-200 text-blue-800 rounded-lg px-4 py-2 mb-3 text-sm">Chiffres provisoires : le dernier mois n'est pas clôturé.</p>@endif
<div class="grid gap-3 sm:grid-cols-3 mb-4">
    <x-chiffre libelle="Produits" :valeur="$M::fc($e['total_produits'])" /><x-chiffre libelle="Charges" :valeur="$M::fc($e['total_charges'])" />
    <x-chiffre :libelle="$e['resultat'] < 0 ? 'Perte' : 'Bénéfice'" :valeur="$M::fc(abs($e['resultat']))" :ton="$e['resultat'] < 0 ? 'alerte' : 'bon'" note="ce qui a été produit moins ce qui a été consommé" />
</div>
<h3 class="text-lg font-bold mb-2">Compte de résultat, du {{ $f($du) }} au {{ $f($au) }}</h3>
<div class="grid md:grid-cols-2 gap-4 items-start">@foreach([['Produits', $e['produits'], $e['total_produits']], ['Charges', $e['charges'], $e['total_charges']]] as [$titre, $lignes, $total])<x-carte :titre="$titre" :nu="true"><table class="dpi-tableau"><tbody>@forelse($lignes as $l)<tr><td><span class="font-mono text-gray-500">{{ $l->compte }}</span> {{ $l->libelle }}</td><td class="num">@nb($l->montant)</td></tr>@empty<tr><td class="text-gray-500">Rien sur cette période.</td><td></td></tr>@endforelse</tbody><tfoot><tr><td>Total</td><td class="num">@nb($total)</td></tr></tfoot></table></x-carte>@endforeach</div>
<h3 class="text-lg font-bold mb-2 mt-2">Bilan au {{ $f($au) }}</h3>
<div class="grid md:grid-cols-2 gap-4 items-start">@foreach([['Actif — ce que l\'hôpital possède', $e['actif'], $e['total_actif']], ['Passif — d\'où vient l\'argent', $e['passif'], $e['total_passif']]] as [$titre, $lignes, $total])<x-carte :titre="$titre" :nu="true"><table class="dpi-tableau"><tbody>@foreach($lignes as $l)<tr><td><span class="font-mono text-gray-500">{{ $l->compte }}</span> {{ $l->libelle }}</td><td class="num">@nb($l->montant)</td></tr>@endforeach</tbody><tfoot><tr><td>Total</td><td class="num">@nb($total)</td></tr></tfoot></table></x-carte>@endforeach</div>
<p class="text-sm text-gray-500">Les achats de médicaments comptent comme charge à leur réception. Pour tenir compte du stock restant en fin d'année, passez une écriture de variation de stock.</p>
@endsection
