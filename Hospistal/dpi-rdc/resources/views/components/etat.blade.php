{{-- Pastille d'état : la couleur redit le mot, elle ne le remplace pas. --}}
@props(['ton' => 'gris'])
<span {{ $attributes->merge(['class' => 'inline-block px-2 py-0.5 rounded-full text-xs font-medium whitespace-nowrap '.(['vert' => 'bg-green-100 text-green-800', 'bleu' => 'bg-blue-100 text-blue-800', 'ambre' => 'bg-amber-100 text-amber-800', 'rouge' => 'bg-red-100 text-red-800'][$ton] ?? 'bg-gray-200 text-gray-700')]) }}>{{ $slot }}</span>
