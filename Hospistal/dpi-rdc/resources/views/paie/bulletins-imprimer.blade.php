@extends('print.layout')
@section('title', 'Bulletin de paie')
@section('service', 'Bulletin de paie — '.$periode->libelleMois())
@section('contenu')
@include('paie._bulletin-style')
<style>.bulletin + .bulletin { break-before: page; margin-top: 40px; }</style>
@isset($pdf)<p class="no-print"><a href="{{ $pdf }}">⬇ Télécharger le PDF</a></p>@endisset
@forelse($bulletins as $b)
<article class="bulletin">
<h2 class="titre-doc">Bulletin de paie — {{ $periode->libelleMois() }}</h2>
@if($periode->statut === 'brouillon')<p class="bloc anormal">Projet : cette paie n'est pas encore validée.</p>@endif
@include('paie._bulletin')
</article>
@empty<p>Aucun bulletin.</p>@endforelse
@endsection
