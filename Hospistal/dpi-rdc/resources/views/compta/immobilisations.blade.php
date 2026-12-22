@extends('layouts.app')
@section('title', 'Immobilisations')
@section('content')
@include('compta._onglets')
@php $M = \App\Support\Montant::class; $B = \App\Support\PlanComptable::BIENS; $actifs = $biens->whereNull('date_sortie'); @endphp
<div class="grid gap-3 sm:grid-cols-3 mb-4"><x-chiffre libelle="Biens en service" :valeur="$actifs->count()" /><x-chiffre libelle="Valeur d'achat" :valeur="$M::fc($actifs->sum('valeur'))" /><x-chiffre libelle="Valeur restante" :valeur="$M::fc($actifs->sum(fn ($b) => $b->valeurNette($arrete)))" :note="'amortissements arrêtés au '.$arrete->format('d/m/Y')" /></div>
@if($peutEcrire && $investissements->isNotEmpty())
<x-carte titre="Investissements à enregistrer" aide="Ces dépenses ont acheté un bien durable qui n'est pas encore au registre."><ul class="text-sm divide-y">@foreach($investissements as $d)<li class="py-2 flex flex-wrap justify-between gap-2"><span>{{ $d->libelle }} — @fc($d->montant_cdf) <span class="text-gray-500">{{ $d->numero }}, {{ $d->date_depense->format('d/m/Y') }}</span></span><button type="button" class="text-blue-700 hover:underline" data-depense="{{ $d->id }}" data-libelle="{{ $d->libelle }}" data-date="{{ $d->date_depense->toDateString() }}" data-valeur="{{ $d->montant_cdf }}">Enregistrer ce bien</button></li>@endforeach</ul></x-carte>
@endif
<x-carte titre="Registre des biens" :nu="true">
    @if($biens->isEmpty())<x-vide>Aucun bien enregistré. Commencez par les appareils, véhicules et bâtiments de l'hôpital.</x-vide>@else
    <table class="dpi-tableau"><thead><tr><th>Code</th><th>Bien</th><th>Acquis le</th><th class="num">Valeur d'achat</th><th>Durée</th><th class="num">Amorti</th><th class="num">Valeur restante</th><th></th></tr></thead><tbody>
    @foreach($biens as $b)<tr class="{{ $b->date_sortie ? 'text-gray-400' : '' }}"><td class="font-mono text-xs">{{ $b->code }}</td><td>{{ $b->designation }}<div class="text-xs text-gray-500">{{ $b->libelleCategorie() }}@if($b->service) · {{ $b->service->nom }}@endif @if($b->numero_serie) · n° {{ $b->numero_serie }}@endif</div></td><td>{{ $b->date_acquisition->format('d/m/Y') }}</td><td class="num">@nb($b->valeur)</td><td>{{ $b->duree_mois ? intdiv($b->duree_mois, 12).' ans'.($b->duree_mois % 12 ? ' '.($b->duree_mois % 12).' mois' : '') : 'non amorti' }}</td><td class="num">@nb($b->amortissementCumule($arrete))</td><td class="num font-semibold">@nb($b->valeurNette($arrete))</td>
        <td>@if($b->date_sortie)sorti le {{ $b->date_sortie->format('d/m/Y') }} ({{ $b->motif_sortie }})@elseif($peutEcrire)<details><summary class="text-red-700 cursor-pointer text-sm">Sortir</summary><form method="POST" action="{{ route('compta.immobilisations.sortir', $b) }}" class="mt-2 grid gap-2 w-52">@csrf<x-champ nom="date_sortie" libelle="Date" type="date" :valeur="today()" requis /><x-champ nom="motif_sortie" libelle="Motif" placeholder="Vendu, volé, hors d'usage" requis /><x-bouton petit genre="danger">Confirmer</x-bouton></form></details>@endif</td></tr>@endforeach
    </tbody></table>@endif
</x-carte>
@if($peutEcrire)
<x-carte titre="Enregistrer un bien" id="nouveau-bien"><form method="POST" action="{{ route('compta.immobilisations.store') }}" id="form-bien">@csrf<input type="hidden" name="depense_id" value="{{ old('depense_id') }}">
    <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3"><x-champ nom="designation" libelle="Désignation" requis /><x-champ nom="categorie" libelle="Famille" :options="array_map(fn ($b) => $b[0], $B)" requis /><x-champ nom="date_acquisition" libelle="Acquis le" type="date" requis /><x-champ nom="valeur" libelle="Valeur d'achat (FC)" type="number" min="1" step="any" requis />
        <x-champ nom="duree_mois" libelle="Durée de vie (mois)" type="number" min="0" max="600" aide="Vide : durée usuelle de la famille." /><x-champ nom="service_id" libelle="Service" :options="$services->pluck('nom', 'id')" vide="—" /><x-champ nom="equipement_id" libelle="Équipement suivi" :options="$equipements->pluck('nom', 'id')" vide="—" /><x-champ nom="numero_serie" libelle="N° de série" /></div>
    <x-bouton class="mt-3">Enregistrer le bien</x-bouton></form></x-carte>
<script>
document.querySelectorAll('[data-depense]').forEach((b) => b.addEventListener('click', () => {
    const f = document.getElementById('form-bien');
    f.depense_id.value = b.dataset.depense; f.designation.value = b.dataset.libelle; f.date_acquisition.value = b.dataset.date; f.valeur.value = b.dataset.valeur;
    f.scrollIntoView({ behavior: 'smooth', block: 'center' }); f.categorie.focus({ preventScroll: true });
}));
</script>
@endif
@endsection
