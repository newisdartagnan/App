{{-- Titre de module et navigation entre ses écrans. Un lien : [route, libellé, motif, droits]. --}}
@props(['titre', 'liens', 'nom'])
<div class="mb-4 dpi-sans-impression">
    <h2 class="text-2xl font-bold text-gray-800 mb-2">{{ $titre }}</h2>
    <nav class="flex flex-wrap gap-2" aria-label="{{ $nom }}">
        @foreach($liens as $l)
        @if(\App\Support\Menu::autorise(auth()->user(), [6 => $l[3] ?? null]))
        <a href="{{ route($l[0]) }}" @if(request()->routeIs(...(array) $l[2])) aria-current="page" @endif
           class="inline-flex items-center min-h-[40px] px-3 rounded-lg border text-sm {{ request()->routeIs(...(array) $l[2]) ? 'bg-blue-700 text-white border-blue-700' : 'bg-white text-blue-700 hover:bg-blue-50' }}">{{ $l[1] }}</a>
        @endif
        @endforeach
    </nav>
</div>
