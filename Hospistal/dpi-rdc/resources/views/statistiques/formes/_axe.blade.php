{{-- Les textes invisibles donnent sa largeur à l'axe ; les visibles se posent en face des repères. --}}
<div class="g-axe" aria-hidden="true">
    @foreach($e['reperes'] as $r)<span>{{ $g->ecrire($r, true) }}</span>@endforeach
    @foreach($e['reperes'] as $r)<b style="bottom: {{ round($r / $e['max'] * 100, 2) }}%">{{ $g->ecrire($r, true) }}</b>@endforeach
</div>
