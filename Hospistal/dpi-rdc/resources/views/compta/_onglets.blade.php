@php
    $livres = ['compta.journal', 'compta.ecritures.*', 'compta.grand-livre', 'compta.balance', 'compta.etats', 'compta.controles', 'compta.plan', 'compta.immobilisations'];
@endphp
<x-onglets titre="📒 Comptabilité" nom="Comptabilité" :liens="[
    ['compta.tableau', 'Vue d\'ensemble', 'compta.tableau', ['compta.view', 'rapport.financier.view']],
    ['compta.production', 'Production', 'compta.production', ['compta.view', 'rapport.financier.view']],
    ['compta.creances', 'Créances', 'compta.creances*', ['compta.view', 'rapport.financier.view']],
    ['compta.fournisseurs', 'Fournisseurs', 'compta.fournisseurs', ['compta.view', 'finance.view']],
    ['compta.journal', 'Livres comptables', $livres, ['compta.view']],
]" />
@if(request()->routeIs(...$livres))
<nav class="flex flex-wrap gap-1 mb-4 border-b text-sm dpi-sans-impression" aria-label="Livres comptables">
    @foreach([
        ['compta.journal', 'Journal', ['compta.journal', 'compta.ecritures.*']], ['compta.grand-livre', 'Grand livre', 'compta.grand-livre'],
        ['compta.balance', 'Balance', 'compta.balance'], ['compta.etats', 'Résultat et bilan', 'compta.etats'],
        ['compta.immobilisations', 'Immobilisations', 'compta.immobilisations'], ['compta.controles', 'Contrôles', 'compta.controles'], ['compta.plan', 'Plan de comptes', 'compta.plan'],
    ] as [$r, $lib, $motif])
    <a href="{{ route($r) }}" class="px-3 min-h-[44px] inline-flex items-center border-b-2 {{ request()->routeIs(...(array) $motif) ? 'border-blue-700 text-blue-700 font-semibold' : 'border-transparent text-gray-600 hover:text-blue-700' }}">{{ $lib }}</a>
    @endforeach
</nav>
@endif
@include('partials._flash')
