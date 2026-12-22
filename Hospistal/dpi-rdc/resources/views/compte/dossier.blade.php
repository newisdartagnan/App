@extends('layouts.app')
@section('title', 'Mon dossier')
@section('content')
@php $M = \App\Support\Montant::class; $T = \App\Models\AbsenceAgent::TYPES; @endphp
<h2 class="text-2xl font-bold text-gray-800 mb-1">Mon dossier d'agent</h2>
@include('partials._flash')
@if(! $agent)<x-carte><p>Votre compte n'est pas encore relié à une fiche du personnel. Demandez au gestionnaire du personnel de la créer : vous verrez alors ici vos bulletins de paie et vos congés.</p></x-carte>@else
<p class="text-sm text-gray-600 mb-4">{{ $agent->matricule }} · {{ $agent->categorie?->libelle }}@if($agent->service) · {{ $agent->service->nom }}@endif</p>
<div class="grid lg:grid-cols-2 gap-4 items-start">
<div><x-carte titre="Mes bulletins de paie" :nu="true">@if($bulletins->isEmpty())<x-vide>Aucun bulletin pour l'instant.</x-vide>@else<table class="dpi-tableau"><thead><tr><th>Mois</th><th class="num">Net</th><th>Payé</th></tr></thead><tbody>@foreach($bulletins as $b)<tr><td><a href="{{ route('compte.bulletin', $b) }}" target="_blank" class="text-blue-700 hover:underline">{{ ucfirst($b->periode->libelleMois()) }}</a></td><td class="num">@fc($b->net)</td><td>{{ $b->paye_le?->format('d/m/Y') ?? 'pas encore' }}</td></tr>@endforeach</tbody></table>@endif</x-carte>
<x-carte titre="Mes avances sur salaire" :nu="true">@if($avances->isNotEmpty())<table class="dpi-tableau"><tbody>@foreach($avances as $a)<tr><td>{{ $a->date_demande->format('d/m/Y') }}</td><td class="num">@fc($a->montant)</td><td>{{ \App\Models\AvanceSalaire::STATUTS[$a->statut] }}@if($a->statut === 'versee') : reste @fc($a->reste())@endif @if($a->reponse)<div class="text-xs text-gray-500">{{ $a->reponse }}</div>@endif</td></tr>@endforeach</tbody></table>@endif
<form method="POST" action="{{ route('compte.avances.store') }}" class="p-4 grid sm:grid-cols-2 gap-3 items-end">@csrf<x-champ nom="montant" libelle="Montant demandé (FC)" type="number" min="1" requis /><x-champ nom="mensualites" libelle="À rembourser en (mois)" type="number" min="1" max="12" valeur="1" requis /><x-champ largeur="sm:col-span-2" nom="motif" libelle="Motif" requis /><x-bouton>Demander une avance</x-bouton></form></x-carte></div>
<div><x-carte titre="Mes congés"><p class="mb-3"><span class="text-2xl font-bold">{{ $conges->reste }} jours</span> <span class="text-sm text-gray-500">de congé annuel restants sur {{ $conges->acquis }}</span></p>
<form method="POST" action="{{ route('compte.conges.store') }}" class="grid sm:grid-cols-2 gap-3 items-end">@csrf<x-champ nom="type" libelle="Nature" :options="\Illuminate\Support\Arr::except($T, ['injustifiee', 'mise_a_pied'])" requis /><x-champ nom="motif" libelle="Motif" /><x-champ nom="du" libelle="Premier jour" type="date" requis /><x-champ nom="au" libelle="Dernier jour" type="date" requis /><x-bouton>Envoyer la demande</x-bouton></form></x-carte>
@if($absences->isNotEmpty())<x-carte titre="Mes demandes" :nu="true"><table class="dpi-tableau"><tbody>@foreach($absences as $a)<tr><td>{{ $T[$a->type] ?? $a->type }}</td><td>{{ $a->du->format('d/m/Y') }} – {{ $a->au->format('d/m/Y') }}</td><td><x-etat :ton="['approuvee' => 'vert', 'demandee' => 'ambre', 'refusee' => 'rouge'][$a->statut]">{{ $a->statut === 'demandee' ? 'En attente' : \App\Models\AbsenceAgent::STATUTS[$a->statut] }}</x-etat>@if($a->reponse)<div class="text-xs text-gray-500">{{ $a->reponse }}</div>@endif</td></tr>@endforeach</tbody></table></x-carte>@endif</div>
</div>
@endif
@endsection
