{{-- Un champ de formulaire : étiquette, saisie, aide. Garde la saisie après une erreur. --}}
@props(['nom', 'libelle', 'type' => 'text', 'valeur' => null, 'options' => null, 'vide' => null, 'aide' => null, 'requis' => false, 'largeur' => ''])
@php
    $id = 'ch-'.\Illuminate\Support\Str::slug(str_replace(['[', ']', '.'], '-', $nom)).'-'.\Illuminate\Support\Str::random(4);
    $cle = rtrim(str_replace(['[', ']'], ['.', ''], $nom), '.');
    $lu = $type === 'password' ? null : old($cle, $valeur instanceof \DateTimeInterface ? $valeur->format('Y-m-d') : $valeur);
    $classe = 'w-full min-h-[44px] border rounded-lg px-3 py-2 bg-white';
@endphp
<div class="{{ $largeur }}">
    <label for="{{ $id }}" class="block text-sm font-medium mb-1">{{ $libelle }}@if($requis)<span class="text-red-600" aria-hidden="true"> *</span>@endif</label>
    @if($options !== null)
    <select id="{{ $id }}" name="{{ $nom }}" @required($requis) {{ $attributes->merge(['class' => $classe]) }}>
        @if($vide !== null)<option value="">{{ $vide }}</option>@endif
        @foreach($options as $k => $v)<option value="{{ $k }}" @selected((string) $lu === (string) $k)>{{ $v }}</option>@endforeach
    </select>
    @elseif($type === 'textarea')
    <textarea id="{{ $id }}" name="{{ $nom }}" rows="2" @required($requis) {{ $attributes->merge(['class' => $classe]) }}>{{ $lu }}</textarea>
    @else
    <input id="{{ $id }}" name="{{ $nom }}" type="{{ $type }}" value="{{ $lu }}" @required($requis) {{ $attributes->merge(['class' => $classe]) }}>
    @endif
    @if($aide)<p class="text-xs text-gray-500 mt-1">{{ $aide }}</p>@endif
</div>
