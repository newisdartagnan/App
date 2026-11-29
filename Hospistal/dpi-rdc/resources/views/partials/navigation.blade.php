@php
    // Sept rubriques au lieu de seize liens : la définition vit dans
    // App\Support\Menu, partagée avec les pages de rubrique, le fil d'Ariane
    // et l'assistant. Tout est en CSS (survol + focus) : aucun script.
    $rubriquesNav = \App\Support\Menu::pour(auth()->user());
    $notifsNonLues = auth()->check()
        ? app(\App\Services\NotificationService::class)->nonLuesPour(auth()->user())
        : 0;
@endphp
<nav class="dpi-nav" style="background-color:#1e3a8a;color:#fff;" aria-label="Menu principal">
    <div class="dpi-nav-inner">
        <a href="{{ route('dashboard') }}" class="nav-lien {{ request()->routeIs('dashboard') ? 'est-actif' : '' }}">🏠 Accès rapides</a>

        @foreach($rubriquesNav as $cle => $rubrique)
        @continue($rubrique['cache'])
        @php $actif = request()->routeIs('rubriques.show') && request()->route('rubrique') === $cle || collect($rubrique['liens'])->contains('actif', true); @endphp
        <div class="nav-groupe">
            <button type="button" class="nav-lien nav-bouton {{ $actif ? 'est-actif' : '' }}" aria-haspopup="true" aria-expanded="false">
                <span aria-hidden="true">{{ $rubrique['icone'] }}</span>&nbsp;{{ $rubrique['libelle'] }}<span class="nav-chevron" aria-hidden="true">▾</span>
            </button>
            <div class="nav-volet">
                <a href="{{ route('rubriques.show', $cle) }}" class="nav-volet-lien font-semibold border-b">Vue d'ensemble — {{ $rubrique['libelle'] }}</a>
                @foreach($rubrique['liens'] as $l)
                <a href="{{ $l->url }}" class="nav-volet-lien {{ $l->actif ? 'est-actif' : '' }}">{{ $l->libelle }}</a>
                @endforeach
            </div>
        </div>
        @endforeach

        <a href="{{ route('assistant.index') }}" title="Assistant intégré (fonctionne sans Internet)"
           class="nav-lien {{ request()->routeIs('assistant.*') ? 'est-actif' : '' }}">🤖 Assistant</a>
        <a href="{{ route('notifications.index') }}" title="Notifications"
           class="nav-lien nav-cloche {{ request()->routeIs('notifications.*') ? 'est-actif' : '' }}">
            🔔@if($notifsNonLues > 0)<span class="nav-pastille">{{ $notifsNonLues }}</span>@endif
        </a>
    </div>
</nav>
