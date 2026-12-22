{{-- Choix d'une période, avec les raccourcis usuels. --}}
@props(['du', 'au'])
@php
    $raccourcis = [
        'Ce mois' => [now()->startOfMonth(), now()], 'Mois dernier' => [now()->startOfMonth()->subMonth(), now()->startOfMonth()->subMonth()->endOfMonth()],
        'Cette année' => [now()->startOfYear(), now()], 'Année dernière' => [now()->subYear()->startOfYear(), now()->subYear()->endOfYear()],
    ];
@endphp
<form method="GET" class="flex flex-wrap items-end gap-2 mb-4 dpi-sans-impression">
    <div><label for="pe-du" class="block text-xs text-gray-600 mb-1">Du</label><input id="pe-du" type="date" name="du" value="{{ $du }}" class="min-h-[44px] border rounded-lg px-3 bg-white"></div>
    <div><label for="pe-au" class="block text-xs text-gray-600 mb-1">Au</label><input id="pe-au" type="date" name="au" value="{{ $au }}" class="min-h-[44px] border rounded-lg px-3 bg-white"></div>
    {{ $slot }}
    <x-bouton genre="clair">Afficher</x-bouton>
    <span class="flex flex-wrap gap-1 text-sm">
        @foreach($raccourcis as $nom => [$a, $b])
        <a href="{{ request()->fullUrlWithQuery(['du' => $a->toDateString(), 'au' => $b->toDateString(), 'page' => null, 'format' => null]) }}"
           class="min-h-[44px] inline-flex items-center px-2 {{ $a->toDateString() === $du && $b->toDateString() === $au ? 'font-bold text-gray-800' : 'text-blue-700 hover:underline' }}">{{ $nom }}</a>
        @endforeach
    </span>
</form>
