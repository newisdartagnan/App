<!DOCTYPE html>
<html lang="fr" data-theme="{{ \App\Http\Controllers\ApparenceController::theme() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#1e40af">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    {{-- Le coupe-circuit du service worker, réglable dans le .env. --}}
    <meta name="sw-actif" content="{{ config('dpi.service_worker') ? '1' : '0' }}">
    <link rel="manifest" href="/manifest.json">
    <link rel="apple-touch-icon" href="/icons/icon-192.png">
    <title>@yield('title', 'DPI-RDC') — {{ config('dpi.establishment_name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="bg-white text-gray-900 min-h-screen">
    <div id="offline-banner" class="hidden bg-amber-500 text-white text-center py-2 text-sm font-medium">
        Mode hors ligne — les données seront synchronisées à la reconnexion
    </div>

    <header class="bg-blue-800 text-white shadow dpi-sans-impression">
        {{-- Le bandeau s'enroule : son bloc de droite faisait 455 px de large
             et ne se réduisait jamais, si bien que sur un téléphone de 390 px
             il poussait toute la page de 134 px vers la droite. --}}
        <div class="max-w-7xl mx-auto px-4 py-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
            <div class="min-w-0">
                <h1 class="text-lg font-bold">DPI-RDC</h1>
                <p class="text-xs text-blue-200 truncate">{{ config('dpi.establishment_name') }}</p>
            </div>
            @auth
            {{-- On ne pouvait chercher un patient que depuis l'écran Patients :
                 il fallait quitter ce qu'on faisait, chercher, revenir. --}}
            <form method="GET" action="{{ route('recherche') }}" class="flex-1 max-w-md mx-4 hidden md:flex">
                <label for="q-entete" class="sr-only">Chercher un patient, une facture, un bon</label>
                <input id="q-entete" name="q" value="{{ request()->routeIs('recherche') ? request()->query('q') : '' }}"
                       placeholder="Nom, dossier, facture, bon d'examen…"
                       class="w-full rounded-l-lg border border-blue-900 px-3 py-1.5 text-sm text-gray-900">
                <button class="bg-blue-900 hover:bg-blue-950 border border-blue-900 rounded-r-lg px-3 text-sm">🔎</button>
            </form>
            <div class="flex items-center gap-2 sm:gap-4 min-w-0">
                @include('partials.sync-status')

                {{--
                    Qui est connecté, et par où l'on s'en va.
                    Un poste d'hôpital passe de main en main toute la journée :
                    sans cette ligne, l'infirmière de nuit signe encore sous le
                    nom du médecin de garde parti à six heures. Elle reste donc
                    sur téléphone — tronquée s'il le faut, jamais supprimée.
                --}}
                <a href="{{ route('compte.index') }}" title="Mon compte" class="flex items-center gap-2 min-w-0 hover:opacity-90">
                    <div class="text-right leading-tight min-w-0 max-w-[9rem] sm:max-w-none">
                        <p class="text-sm font-semibold truncate">{{ auth()->user()->nom_complet }}</p>
                        <p class="text-xs text-blue-200 truncate">{{ auth()->user()->libelleRoles() }}</p>
                    </div>
                    @include('compte._avatar', ['u' => auth()->user(), 'taille' => 36])
                </a>
                @php $chatNonLus = \App\Http\Controllers\MessagerieController::compterNonLus(auth()->user()); @endphp
                <a href="{{ route('messagerie.index') }}" title="Chat — messages" id="chat-lien"
                   data-url="{{ route('messagerie.non-lus') }}" data-non-lus="{{ $chatNonLus }}"
                   class="relative bg-blue-900 hover:bg-blue-950 text-white text-xs font-semibold rounded-lg px-3
                          inline-flex items-center justify-center min-h-[44px] min-w-[44px] shrink-0">
                    💬<span class="hidden sm:inline">&nbsp;Chat</span>
                    <span id="chat-voyant" class="{{ $chatNonLus > 0 ? '' : 'hidden' }} absolute -top-1 -right-1 min-w-[18px] h-[18px] px-1 rounded-full bg-amber-400 text-amber-950 text-[11px] font-bold leading-[18px] text-center">{{ $chatNonLus }}</span>
                </a>
                <a href="{{ route('apparence.index') }}" title="Apparence — choisir un thème"
                   class="bg-blue-900 hover:bg-blue-950 text-white text-xs font-semibold rounded-lg px-3
                          inline-flex items-center justify-center min-h-[44px] min-w-[44px] shrink-0">
                    🎨
                </a>
                {{-- Sur téléphone les libellés tombent, les pictogrammes restent :
                     la cible garde ses 44 px, le bandeau tient sur une ligne. --}}
                <a href="{{ route('parcours.moi') }}" title="Mon temps d'utilisation"
                   class="bg-blue-900 hover:bg-blue-950 text-white text-xs font-semibold rounded-lg px-3
                          inline-flex items-center justify-center min-h-[44px] min-w-[44px] shrink-0">
                    ⏱️<span class="hidden sm:inline">&nbsp;Mon temps</span>
                </a>
                <form method="POST" action="{{ route('logout') }}" class="shrink-0">
                    @csrf
                    <button class="bg-blue-900 hover:bg-blue-950 text-white text-xs font-semibold rounded-lg px-3
                                   inline-flex items-center justify-center min-h-[44px] min-w-[44px]"
                            title="Fermer la session — le poste redevient disponible">
                        <span class="hidden sm:inline">Se déconnecter</span>
                        <span class="sm:hidden" aria-hidden="true">⏻</span>
                        <span class="sr-only sm:hidden">Se déconnecter</span>
                    </button>
                </form>
            </div>
            @endauth
        </div>
    </header>

    @auth
        @include('partials.navigation')
    @endauth

    <main class="max-w-7xl mx-auto px-4 py-6">
        @auth
        @if(auth()->user()->roles->isEmpty())
        <div class="mb-4 rounded-lg px-4 py-3 text-sm border bg-amber-50 border-amber-300 text-amber-900">
            Vous ne pouvez rien faire dans le système, vous ne disposez d'aucun rôle ni d'aucune permission. Demandez à l'administrateur de vous attribuer un rôle.
        </div>
        @endif
        @include('partials.fil-ariane')
        <div class="max-w-7xl mx-auto dpi-sans-impression">@include('partials._flash')</div>
        @endauth
        @yield('content')
    </main>

    @auth
    <script>
    // Voyant du chat : relu toutes les 20 s ; un signal sonore annonce un
    // nouveau message. Aucun serveur de diffusion : le réseau local suffit.
    (function () {
        var lien = document.getElementById('chat-lien'), voyant = document.getElementById('chat-voyant');
        if (!lien) return;
        var n = parseInt(lien.dataset.nonLus || '0', 10);
        function son() {
            try {
                var ctx = new (window.AudioContext || window.webkitAudioContext)(), o = ctx.createOscillator(), g = ctx.createGain();
                o.frequency.value = 660; o.connect(g); g.connect(ctx.destination); g.gain.value = 0.15;
                o.start(); o.stop(ctx.currentTime + 0.25);
            } catch (e) {}
        }
        setInterval(function () {
            fetch(lien.dataset.url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (d) {
                    if (!d) return;
                    if (d.non_lus > n) son();
                    n = d.non_lus;
                    voyant.textContent = n;
                    voyant.classList.toggle('hidden', n === 0);
                }).catch(function () {});
        }, 20000);
    })();
    </script>
    @endauth

    @livewireScriptConfig
    @livewireScripts
</body>
</html>
