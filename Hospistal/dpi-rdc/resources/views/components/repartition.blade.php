{{-- Barre « qui paie » : assurance, ticket modérateur, patient payant. La
     longueur dit le poids de la ligne, les couleurs le partage. --}}
@props(['ligne', 'max'])
@php $total = max(0, $ligne->assurance) + max(0, $ligne->ticket) + max(0, $ligne->payant); $largeur = $max > 0 ? $total / $max * 100 : 0; @endphp
<div class="graph-barre" style="width: {{ round($largeur, 1) }}%; min-width: 3px" role="img"
     aria-label="Assurances {{ \App\Support\Montant::fc($ligne->assurance) }}, ticket modérateur {{ \App\Support\Montant::fc($ligne->ticket) }}, patients payants {{ \App\Support\Montant::fc($ligne->payant) }}"
     title="Assurances {{ \App\Support\Montant::fc($ligne->assurance) }} · Ticket modérateur {{ \App\Support\Montant::fc($ligne->ticket) }} · Patients payants {{ \App\Support\Montant::fc($ligne->payant) }}">
    @foreach(['assurance', 'ticket', 'payant'] as $s)
    @if($total > 0 && $ligne->{$s} > 0)<span style="flex: {{ round($ligne->{$s} / $total * 100, 2) }}; background: var(--graph-{{ $s }})"></span>@endif
    @endforeach
</div>
