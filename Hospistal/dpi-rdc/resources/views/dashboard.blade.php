@extends('layouts.app')

@section('title', 'Accès rapides')

@section('content')
@php
    $heure = (int) now()->format('G');
    $salut = $heure < 12 ? 'Bonjour' : ($heure < 18 ? 'Bon après-midi' : 'Bonsoir');
    // Teintes des domaines : bordure, fond de l'icône, titre.
    $teintes = [
        'bleu' => ['border-l-blue-500', 'bg-blue-50 text-blue-700', 'text-blue-800'],
        'vert' => ['border-l-emerald-500', 'bg-emerald-50 text-emerald-700', 'text-emerald-800'],
        'violet' => ['border-l-violet-500', 'bg-violet-50 text-violet-700', 'text-violet-800'],
        'ambre' => ['border-l-amber-500', 'bg-amber-50 text-amber-700', 'text-amber-800'],
        'ardoise' => ['border-l-slate-500', 'bg-slate-100 text-slate-700', 'text-slate-800'],
    ];
    $occupation = $stats['lits_total'] > 0 ? (int) round($stats['lits_occupes'] / $stats['lits_total'] * 100) : null;
@endphp
<div class="space-y-6">

    {{-- Bandeau d'accueil : qui je suis, l'heure de l'établissement, la recherche --}}
    <section class="rounded-2xl text-white shadow-md overflow-hidden"
             style="background: linear-gradient(120deg, #1e3a8a 0%, #1d4ed8 55%, #0f766e 100%);">
        <div class="p-5 md:p-6 grid gap-5 md:grid-cols-5 items-center">
            <div class="md:col-span-3">
                <p class="text-blue-100 text-sm">{{ config('dpi.establishment_name') }}</p>
                <h2 class="text-2xl md:text-3xl font-bold mt-1">{{ $salut }}, {{ auth()->user()->prenom ?: auth()->user()->nom_complet }}</h2>
                <p class="mt-1 text-sm text-blue-100">{{ auth()->user()->libelleRoles() }}</p>

                <form method="GET" action="{{ route('recherche') }}" class="mt-4 flex max-w-xl">
                    <label for="q-accueil" class="sr-only">Rechercher un patient, une facture, un bon</label>
                    <input id="q-accueil" name="q" type="search" autocomplete="off"
                           placeholder="Nom du patient, n° de dossier, facture…"
                           class="flex-1 min-w-0 min-h-[48px] rounded-l-xl border-0 bg-white px-4 text-gray-900 placeholder:text-gray-500">
                    <button class="min-h-[48px] px-5 rounded-r-xl bg-white/20 hover:bg-white/30 font-semibold">Chercher</button>
                </form>
            </div>

            {{-- L'horloge part de l'heure du serveur (fuseau de l'établissement)
                 et avance chaque seconde : un poste à l'heure fausse n'y
                 change rien. --}}
            <div class="md:col-span-2 md:text-right">
                <p id="horloge" class="text-5xl font-bold tabular-nums tracking-tight"
                   data-serveur="{{ now()->getTimestampMs() }}" data-fuseau="{{ config('app.timezone') }}">{{ now()->format('H:i') }}</p>
                <p id="horloge-date" class="text-blue-100">{{ now()->translatedFormat('l j F Y') }}</p>
                <p class="text-xs text-blue-200 mt-1">Heure de {{ str_replace(['Africa/', '_'], ['', ' '], config('app.timezone')) }}</p>
            </div>
        </div>

        <div class="grid grid-cols-2 md:grid-cols-4 bg-black/15 text-center divide-x divide-white/10">
            <div class="py-3"><p class="text-2xl font-bold">{{ $stats['consultations'] }}</p><p class="text-xs text-blue-100">consultations aujourd'hui</p></div>
            <div class="py-3"><p class="text-2xl font-bold">{{ $stats['urgences'] }}</p><p class="text-xs text-blue-100">urgences aujourd'hui</p></div>
            <div class="py-3"><p class="text-2xl font-bold">{{ $stats['admissions'] }}</p><p class="text-xs text-blue-100">arrivées du jour</p></div>
            <div class="py-3"><p class="text-2xl font-bold">{{ $stats['lits_occupes'] }}<span class="text-base font-normal text-blue-200">/{{ $stats['lits_total'] }}</span></p>
                <p class="text-xs text-blue-100">lits occupés{{ $occupation !== null ? ' ('.$occupation.' %)' : '' }}</p></div>
        </div>
    </section>

    <div class="grid gap-6 lg:grid-cols-3 items-start">

        {{-- Ce qui m'attend --}}
        <section class="bg-white border rounded-2xl shadow-sm p-5 lg:order-2">
            <div class="flex items-center justify-between mb-3">
                <h3 class="text-lg font-semibold text-gray-800">💼 Ce qui vous attend</h3>
                @if($nbTaches > 0)<span class="px-2.5 py-1 rounded-full bg-red-600 text-white text-sm font-bold">{{ $nbTaches }}</span>@endif
            </div>
            @if($taches->isEmpty())
                <p class="text-sm text-gray-500">Aucune file de travail n'est rattachée à votre rôle.</p>
            @else
            <ul class="space-y-2">
                @foreach($taches as $t)
                <li class="flex items-center justify-between gap-3 rounded-xl px-3 py-2 {{ $t['nombre'] > 0 ? 'bg-amber-50' : 'bg-gray-50' }}">
                    <span class="text-sm"><span aria-hidden="true">{{ $t['icone'] }}</span> {{ $t['titre'] }}</span>
                    <span class="font-bold {{ $t['nombre'] > 0 ? 'text-amber-800' : 'text-gray-400' }}">{{ $t['nombre'] }}</span>
                </li>
                @endforeach
            </ul>
            @endif
            <a href="{{ route('taches.index') }}" class="mt-4 flex items-center justify-center min-h-[44px] rounded-xl bg-blue-700 hover:bg-blue-800 text-white font-semibold">Ouvrir mes tâches →</a>
        </section>

        {{-- Raccourcis rangés par domaine --}}
        <div class="lg:col-span-2 lg:order-1 space-y-5">
            @foreach($raccourcis as $domaine => $groupe)
            @php [$bordure, $pastille, $titreCouleur] = $teintes[$groupe['couleur']]; @endphp
            <section>
                <h3 class="text-xs font-bold uppercase tracking-wider {{ $titreCouleur }} mb-2">{{ $domaine }}</h3>
                <div class="grid gap-3 sm:grid-cols-2">
                    @foreach($groupe['liens'] as $l)
                    <div class="relative bg-white border border-gray-200 border-l-4 {{ $bordure }} rounded-xl shadow-sm hover:shadow-md transition flex items-center gap-3 p-3">
                        <span class="shrink-0 w-11 h-11 rounded-full flex items-center justify-center text-xl {{ $pastille }}" aria-hidden="true">{{ $l->icone }}</span>
                        <a href="{{ $l->url }}" class="flex-1 min-w-0 after:absolute after:inset-0">
                            <span class="block font-semibold text-gray-900">{{ $l->titre }}</span>
                            <span class="block text-xs text-gray-500 truncate">{{ $l->description }}</span>
                        </a>
                        @if($l->nouveau)
                        <a href="{{ $l->nouveau }}" title="Ajouter — {{ $l->titre }}"
                           class="relative z-10 shrink-0 inline-flex items-center justify-center w-10 h-10 rounded-lg border text-lg text-blue-700 hover:bg-blue-50">＋<span class="sr-only">Ajouter</span></a>
                        @endif
                    </div>
                    @endforeach
                </div>
            </section>
            @endforeach
        </div>
    </div>

    {{-- Les services et leurs lits --}}
    @if($services->isNotEmpty())
    <section>
        <h3 class="text-xs font-bold uppercase tracking-wider text-gray-600 mb-2">Services et occupation des lits</h3>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            @foreach($services as $s)
            @php $taux = $s->lits_total > 0 ? (int) round($s->lits_occupes / $s->lits_total * 100) : null; @endphp
            <a href="{{ route('services.show', $s) }}" class="bg-white border rounded-xl p-3 hover:bg-gray-50">
                <span class="flex items-center justify-between gap-2">
                    <span class="font-semibold text-gray-800 truncate">{{ $s->nom }}</span>
                    <span class="text-xs text-gray-500 whitespace-nowrap">{{ $s->lits_total > 0 ? $s->lits_occupes.'/'.$s->lits_total.' lits' : 'sans lit' }}</span>
                </span>
                @if($taux !== null)
                <span class="mt-2 block h-1.5 rounded-full bg-gray-100 overflow-hidden" aria-hidden="true">
                    <span class="block h-1.5 rounded-full {{ $taux >= 90 ? 'bg-red-500' : ($taux >= 70 ? 'bg-amber-500' : 'bg-emerald-500') }}" style="width: {{ $taux }}%"></span>
                </span>
                @endif
            </a>
            @endforeach
        </div>
    </section>
    @endif
</div>

<script>
(function () {
    var el = document.getElementById('horloge'), date = document.getElementById('horloge-date');
    if (!el || !window.Intl) return;
    // Écart entre l'horloge du serveur et celle du poste, mesuré au chargement.
    var ecart = parseInt(el.dataset.serveur, 10) - Date.now();
    var fuseau = el.dataset.fuseau;
    var fmtHeure, fmtDate;
    try {
        fmtHeure = new Intl.DateTimeFormat('fr-FR', { timeZone: fuseau, hour: '2-digit', minute: '2-digit', second: '2-digit' });
        fmtDate = new Intl.DateTimeFormat('fr-FR', { timeZone: fuseau, weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
    } catch (e) { return; }
    function tic() {
        var maintenant = new Date(Date.now() + ecart);
        el.textContent = fmtHeure.format(maintenant);
        date.textContent = fmtDate.format(maintenant);
    }
    tic();
    setInterval(tic, 1000);
})();
</script>
@endsection
