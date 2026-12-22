{{-- Bouton ou lien d'action. --}}
@props(['lien' => null, 'genre' => 'plein', 'petit' => false])
@php
    $classe = 'inline-flex items-center justify-center rounded-lg font-semibold '.($petit ? 'min-h-[36px] px-3 text-sm ' : 'min-h-[44px] px-4 ')
        .(['plein' => 'bg-blue-700 hover:bg-blue-800 text-white', 'clair' => 'bg-white border text-blue-700 hover:bg-blue-50', 'danger' => 'bg-white border border-red-200 text-red-700 hover:bg-red-50', 'vert' => 'bg-green-700 hover:bg-green-800 text-white'][$genre] ?? '');
@endphp
@if($lien)<a href="{{ $lien }}" {{ $attributes->merge(['class' => $classe]) }}>{{ $slot }}</a>@else<button {{ $attributes->merge(['class' => $classe]) }}>{{ $slot }}</button>@endif
