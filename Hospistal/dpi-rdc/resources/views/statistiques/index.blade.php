@extends('layouts.app')
@section('title', 'Statistiques')
@section('content')
{{-- Sur le papier, plus de menu ni d'en-tête : la feuille dit elle-même d'où elle vient. --}}
<p class="dpi-papier text-center font-bold border-b pb-2 mb-3">{{ mb_strtoupper(config('dpi.establishment_name')) }}<span class="block text-xs font-normal">{{ $onglets[$onglet] }} · imprimé le {{ now()->format('d/m/Y à H:i') }} par {{ trim(auth()->user()->prenom.' '.auth()->user()->nom) }}</span></p>
@php $adresse = fn (array $q) => route('statistiques.index', $q + ['onglet' => $onglet] + $p->parametres()); @endphp
<div class="flex flex-wrap items-center justify-between gap-2 mb-3">
    <h2 class="text-2xl font-bold text-gray-800">📊 Statistiques de pilotage</h2>
    <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm dpi-sans-impression">
        @if(auth()->user()?->hasAnyRole(['super_admin', 'directeur', 'infirmier_chef', 'agent_admin']))<a href="{{ route('snis.index') }}" class="text-blue-700 hover:underline">📋 Rapport mensuel SNIS</a>@endif
        @if(auth()->user()?->hasAnyRole(['super_admin', 'directeur', 'infirmier_chef']))<a href="{{ route('parcours.attente') }}" class="text-blue-700 hover:underline">⏳ L'attente à l'hôpital</a>@endif
        <a href="{{ $adresse(['format' => 'csv']) }}" class="min-h-[36px] inline-flex items-center px-3 rounded border text-blue-700 hover:bg-blue-50">⬇ Excel (CSV)</a>
        <button type="button" data-imprimer class="min-h-[36px] inline-flex items-center px-3 rounded border text-blue-700 hover:bg-blue-50">🖨 Imprimer</button>
    </div>
</div>

<nav class="flex flex-wrap gap-2 mb-4 dpi-sans-impression" aria-label="Statistiques">
    @foreach($onglets as $cle => $libelle)
    <a href="{{ route('statistiques.index', ['onglet' => $cle] + $p->parametres()) }}" @if($onglet === $cle) aria-current="page" @endif
       class="inline-flex items-center min-h-[40px] px-3 rounded-lg border text-sm {{ $onglet === $cle ? 'bg-blue-700 text-white border-blue-700' : 'bg-white text-blue-700 hover:bg-blue-50' }}">{{ $libelle }}</a>
    @endforeach
</nav>

{{-- Une seule période pour toute la page : les chiffres se répondent. --}}
<form method="GET" class="flex flex-wrap items-end gap-2 mb-2 dpi-sans-impression">
    <input type="hidden" name="onglet" value="{{ $onglet }}">
    <div><label for="st-debut" class="block text-xs text-gray-600 mb-1">Du</label><input id="st-debut" type="date" name="debut" value="{{ $p->du->toDateString() }}" class="min-h-[44px] border rounded-lg px-3 bg-white"></div>
    <div><label for="st-fin" class="block text-xs text-gray-600 mb-1">Au</label><input id="st-fin" type="date" name="fin" value="{{ $p->au->toDateString() }}" max="{{ today()->toDateString() }}" class="min-h-[44px] border rounded-lg px-3 bg-white"></div>
    <div><label for="st-comparer" class="block text-xs text-gray-600 mb-1">Comparer à</label>
        <select id="st-comparer" name="comparer" class="min-h-[44px] border rounded-lg px-3 bg-white">@foreach(\App\Support\PeriodeStatistique::COMPARAISONS as $k => $v)<option value="{{ $k }}" @selected($p->comparaison === $k)>{{ $v }}</option>@endforeach</select></div>
    <x-bouton genre="clair">Afficher</x-bouton>
    <span class="flex flex-wrap text-sm">
        @foreach(\App\Support\PeriodeStatistique::raccourcis() as $nom => [$a, $b])
        @php $ici = $a === $p->du->toDateString() && $b === $p->au->toDateString(); @endphp
        <a href="{{ $adresse(['debut' => $a, 'fin' => $b]) }}" @if($ici) aria-current="true" @endif class="min-h-[44px] inline-flex items-center px-2 {{ $ici ? 'font-bold text-gray-800' : 'text-blue-700 hover:underline' }}">{{ $nom }}</a>
        @endforeach
    </span>
</form>
<p class="text-sm text-gray-700 mb-4"><strong>{{ ucfirst($p->texte()) }}</strong>@if($p->compare()), comparé {{ $p->contre() }}@endif.@if($debut) <span class="text-amber-700">{{ $debut }}</span>@endif</p>

@if($alerte)
<p class="bg-amber-50 border border-amber-200 text-amber-800 rounded-lg px-4 py-2 mb-4 text-sm">⚠ {{ $alerte[0] }} @if($alerte[1])<a href="{{ $alerte[1] }}" class="underline font-semibold">Voir la liste</a>@endif</p>
@endif

<div class="g-tuiles grid gap-3 grid-cols-2 {{ count($chiffres) === 5 ? 'lg:grid-cols-5' : 'lg:grid-cols-4' }} mb-4">
    @foreach($chiffres as $c)<x-chiffre :libelle="$c['libelle']" :valeur="$c['valeur']" :note="$c['note'] ?? null" :evolution="$c['evolution'] ?? null" :lien="$c['lien'] ?? null" class="{{ $loop->last && $loop->odd ? 'col-span-2 lg:col-span-1' : '' }}" />@endforeach
</div>

{{-- Une carte seule sur sa ligne prend toute la largeur. --}}
@php $demies = collect($graphiques)->reject(fn ($g) => $g->plus['large'] ?? false); $seule = $demies->count() % 2 ? $demies->last() : null; @endphp
<div class="g-grille grid lg:grid-cols-2 gap-4">
    @foreach($graphiques as $g)<x-graphique :g="$g" :class="$g === $seule ? 'lg:col-span-2' : ''" />@endforeach
</div>
@endsection
