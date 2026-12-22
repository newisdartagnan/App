@extends('print.layout')
@section('title', 'Engagement '.$engagement->numero)
@section('service', 'Service de recouvrement')
@section('numero')<div class="numero">{{ $engagement->numero }}</div>@endsection
@section('contenu')
@php $M = \App\Support\Montant::class; $p = $engagement->patient; @endphp
<h2 class="titre-doc">Reconnaissance de dette et engagement de paiement</h2>
<div class="info-patient bloc"><div>Patient : <strong>{{ $p->nom_complet }}</strong></div><div>Dossier : {{ $p->dossier_number }}</div><div>Téléphone : {{ $p->telephone ?: '—' }}</div><div>Date : {{ $engagement->date_engagement->format('d/m/Y') }}</div></div>
<p class="bloc" style="line-height: 1.7">Je soussigné(e) reconnais devoir à {{ config('dpi.establishment_name') }} la somme de <strong>{{ $M::fc($engagement->montant_cdf) }}</strong> pour les soins reçus, et m'engage à la payer selon les échéances suivantes :</p>
<table class="donnees bloc"><thead><tr><th>Échéance</th><th>Date</th><th class="num">Montant</th></tr></thead><tbody>
@foreach($engagement->suivi as $i => $s)<tr><td>{{ $i + 1 }}</td><td>{{ $s->date->format('d/m/Y') }}</td><td class="num">{{ $M::fc($s->montant) }}</td></tr>@endforeach
<tr class="total-row"><td colspan="2">Total</td><td class="num">{{ $M::fc($engagement->montant_cdf) }}</td></tr></tbody></table>
@if($engagement->garant_nom)<p class="bloc">Garant : <strong>{{ $engagement->garant_nom }}</strong> {{ $engagement->garant_telephone }}, qui s'engage à payer si le patient ne le fait pas.</p>@endif
@if($engagement->observations)<p class="bloc">{{ $engagement->observations }}</p>@endif
<div class="signature"><div class="cadre"><div class="ligne">Le patient{{ $engagement->garant_nom ? ' et son garant' : '' }}</div></div><div class="cadre"><div class="ligne">Pour l'hôpital</div></div></div>
@endsection
