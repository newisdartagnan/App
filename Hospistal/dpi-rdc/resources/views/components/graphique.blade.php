{{-- Un graphique dans sa carte, avec ses chiffres dessous. --}}
@props(['g'])
@php $t = $g->tableau(); $large = $g->plus['large'] ?? false; @endphp
<x-carte :titre="$g->titre" :aide="$g->plus['aide'] ?? null" {{ $attributes->merge(['class' => '!mb-0 dpi-bloc-insecable '.($large ? 'g-large lg:col-span-2' : '')]) }}>
    @if($g->vide())
    <p class="py-8 text-center text-gray-500 text-sm">Aucune donnée sur cette période.</p>
    @else
    @include('statistiques.formes.'.$g->forme)
    @if($g->plus['note'] ?? null)<p class="text-sm text-gray-600 mt-3">{{ $g->plus['note'] }}</p>@endif
    @if(! in_array($g->forme, ['jauges'], true))
    <details class="mt-3 text-sm dpi-sans-impression"><summary class="text-blue-700 cursor-pointer w-fit">Voir les chiffres</summary>
        <div class="overflow-x-auto max-h-80 mt-2"><table class="dpi-tableau">
            <thead><tr>@foreach($t['colonnes'] as $i => $c)<th class="{{ $i ? 'num' : '' }}">{{ $c }}</th>@endforeach</tr></thead>
            <tbody>@foreach($t['lignes'] as $l)<tr>@foreach($l as $i => $v)<td class="{{ $i ? 'num' : '' }}">{{ $i && ! is_string($v) ? $g->ecrire($v) : $v }}</td>@endforeach</tr>@endforeach</tbody>
        </table></div>
    </details>
    @endif
    @endif
</x-carte>
