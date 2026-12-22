{{-- Un encadré titré. --}}
@props(['titre' => null, 'aide' => null, 'nu' => false])
<section {{ $attributes->merge(['class' => 'bg-white rounded-xl shadow mb-4 dpi-carte']) }}>
    @if($titre || isset($actions))
    <header class="flex flex-wrap items-center justify-between gap-2 px-4 pt-3 pb-2">
        <div><h3 class="font-semibold text-gray-800">{{ $titre }}</h3>@if($aide)<p class="text-xs text-gray-500">{{ $aide }}</p>@endif</div>
        @isset($actions)<div class="flex flex-wrap gap-2 text-sm dpi-sans-impression">{{ $actions }}</div>@endisset
    </header>
    @endif
    <div class="{{ $nu ? 'overflow-x-auto' : 'px-4 pb-4 '.($titre ? '' : 'pt-4') }}">{{ $slot }}</div>
</section>
