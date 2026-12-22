{{-- Un chiffre qui compte, son libellé, et ce qui l'explique. --}}
@props(['libelle', 'valeur', 'note' => null, 'ton' => '', 'lien' => null, 'puce' => null, 'evolution' => null])
@php $couleur = ['alerte' => 'text-red-700', 'bon' => 'text-green-700', 'attention' => 'text-amber-600'][$ton] ?? 'text-gray-800'; @endphp
<{{ $lien ? 'a' : 'div' }} @if($lien) href="{{ $lien }}" @endif {{ $attributes->merge(['class' => 'block bg-white rounded-xl shadow px-4 py-3 '.($lien ? 'hover:bg-blue-50' : '')]) }}>
    <p class="text-sm text-gray-600">@if($puce)<span class="graph-puce" style="background: var(--graph-{{ $puce }})"></span>@endif{{ $libelle }}</p>
    <p class="text-xl font-bold {{ $couleur }}">{{ $valeur }}</p>
    @if($evolution)<p class="text-xs mt-0.5 text-gray-500"><span class="font-semibold {{ ['bon' => 'text-green-700', 'alerte' => 'text-red-700'][$evolution['ton']] ?? 'text-gray-700' }}">{{ $evolution['texte'] }}</span> {{ $evolution['contre'] }}</p>@endif
    @if($note)<p class="text-xs text-gray-500 mt-0.5">{{ $note }}</p>@endif
</{{ $lien ? 'a' : 'div' }}>
