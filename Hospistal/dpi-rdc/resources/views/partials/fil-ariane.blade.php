{{--
    Fil d'Ariane : chaque écran dit où il se trouve et ramène à sa rubrique.
    Il se déduit de la route, à partir du menu (App\Support\Menu).
--}}
@php
    $routeCourante = request()->route()?->getName();
    $rattache = \App\Support\Menu::rattachement(\App\Support\Menu::routeCourante());
@endphp
@if($rattache && $routeCourante !== 'dashboard')
<nav class="fil-ariane mb-4 flex flex-wrap items-center gap-1 text-sm text-gray-600 dpi-sans-impression" aria-label="Fil d'Ariane">
    <a href="{{ route('rubriques.show', $rattache['cle']) }}" class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-blue-50 text-blue-800 font-semibold hover:bg-blue-100">← {{ $rattache['rubrique'] }}</a>
    @if($rattache['lien'] && $rattache['route_lien'] !== $routeCourante && $rattache['url_lien'])
        <span aria-hidden="true">›</span>
        <a href="{{ $rattache['url_lien'] }}" class="px-1 text-blue-700 hover:underline">{{ $rattache['lien'] }}</a>
    @elseif($rattache['lien'])
        <span aria-hidden="true">›</span>
        <span class="px-1 font-medium text-gray-800" aria-current="page">{{ $rattache['lien'] }}</span>
    @endif
</nav>
@elseif(request()->routeIs('rubriques.show'))
<nav class="fil-ariane mb-4 text-sm dpi-sans-impression" aria-label="Fil d'Ariane">
    <a href="{{ route('dashboard') }}" class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-blue-50 text-blue-800 font-semibold hover:bg-blue-100">← Accès rapides</a>
</nav>
@endif
