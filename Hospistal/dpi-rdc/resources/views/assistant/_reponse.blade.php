<div class="flex">
    <div class="max-w-[90%] rounded-2xl rounded-bl-sm bg-white border px-4 py-3 text-sm space-y-2">
        <p>{{ $r['texte'] }}</p>
        @if($r['lignes'])
        <ul class="list-disc list-inside space-y-1">@foreach($r['lignes'] as $l)<li>{{ $l }}</li>@endforeach</ul>
        @endif
        @if($r['liens'])
        <div class="flex flex-wrap gap-2 pt-1">@foreach($r['liens'] as [$lib, $url])<a href="{{ $url }}" class="inline-flex items-center min-h-[36px] px-3 rounded-lg bg-blue-50 text-blue-800 font-semibold hover:bg-blue-100">{{ $lib }} →</a>@endforeach</div>
        @endif
    </div>
</div>
