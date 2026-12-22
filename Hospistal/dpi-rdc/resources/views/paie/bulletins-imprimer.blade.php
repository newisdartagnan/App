@extends('print.layout')
@section('title', 'Bulletin de paie')
@section('service', 'Bulletin de paie — '.$periode->libelleMois())
@section('contenu')
@php $M = \App\Support\Montant::class; $A = \App\Models\Agent::class; @endphp
<style>.bulletin + .bulletin { break-before: page; margin-top: 40px; } .bulletin table.donnees td { padding: 4px 8px; }</style>
@forelse($bulletins as $b)
@php $a = $b->agent; $g = $b->lignes->groupBy('sens'); @endphp
<article class="bulletin">
<h2 class="titre-doc">Bulletin de paie — {{ $periode->libelleMois() }}</h2>
@if($periode->statut === 'brouillon')<p class="bloc anormal">Projet : cette paie n'est pas encore validée.</p>@endif
<div class="info-patient bloc"><div>Agent : <strong>{{ $a?->nom_complet }}</strong></div><div>Bulletin : {{ $b->numero }}</div><div>Matricule : {{ $a?->matricule }}</div><div>N° CNSS : {{ $a?->numero_cnss ?: '—' }}</div><div>Catégorie : {{ $b->categorie_libelle }}</div><div>Service : {{ $b->service?->nom ?? '—' }}</div><div>Fonction : {{ $b->fonction ?: '—' }}</div><div>Embauche : {{ $a?->date_embauche?->format('d/m/Y') ?? '—' }}</div><div>Jours payés : {{ (int) $b->jours_payes }} sur {{ (int) $b->jours_ouvrables }}</div><div>Personnes à charge : {{ $a?->personnes_a_charge }}</div></div>
<table class="donnees"><thead><tr><th>Désignation</th><th class="num">Base</th><th class="num">Taux ou nombre</th><th class="num">Gains</th><th class="num">Retenues</th></tr></thead><tbody>
@foreach(['gain', 'retenue'] as $sens)@foreach($g[$sens] ?? [] as $l)<tr><td>{{ $l->libelle }}</td><td class="num">{{ $l->base !== null ? $M::nombre($l->base) : '' }}</td><td class="num">{{ $l->tauxLisible() }}</td><td class="num">{{ $sens === 'gain' ? $M::nombre($l->montant) : '' }}</td><td class="num">{{ $sens === 'retenue' ? $M::nombre($l->montant) : '' }}</td></tr>@endforeach @endforeach
<tr class="total-row"><td colspan="3">Totaux</td><td class="num">{{ $M::nombre($b->brut) }}</td><td class="num">{{ $M::nombre($b->totalRetenues()) }}</td></tr>
<tr class="total-row"><td colspan="3" style="font-size: 14px">Net à payer</td><td class="num" colspan="2" style="font-size: 14px">{{ $M::fc($b->net) }}</td></tr></tbody></table>
<p class="bloc" style="margin-top: 8px">Payé par {{ mb_strtolower($A::MODES_PAIEMENT[$b->mode_paiement] ?? $b->mode_paiement) }}{{ $b->coordonnees_paiement ? ' — '.$b->coordonnees_paiement : '' }}{{ $b->paye_le ? ', le '.$b->paye_le->format('d/m/Y') : '' }}.</p>
@if(($g['patronale'] ?? collect())->isNotEmpty())<p class="bloc" style="color: #555">À charge de l'hôpital, en plus du salaire : @foreach($g['patronale'] as $l){{ $l->libelle }} {{ $M::fc($l->montant) }}{{ $loop->last ? '.' : ' ; ' }}@endforeach</p>@endif
<div class="signature"><div class="cadre"><div class="ligne">L'employeur</div></div><div class="cadre"><div class="ligne">L'agent</div></div></div>
</article>
@empty<p>Aucun bulletin.</p>@endforelse
@endsection
