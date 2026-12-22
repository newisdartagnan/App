@extends('layouts.app')
@section('title', $agent->exists ? 'Modifier '.$agent->nom_complet : 'Nouvel agent')
@section('content')
@include('personnel._onglets')
@php $A = \App\Models\Agent::class; @endphp
<form method="POST" action="{{ $agent->exists ? route('personnel.update', $agent) : route('personnel.store') }}">@csrf @if($agent->exists) @method('PUT') @endif
    <x-carte titre="Identité"><div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3">
        <x-champ nom="matricule" libelle="Matricule" :valeur="$agent->matricule" requis /><x-champ nom="nom" libelle="Nom" :valeur="$agent->nom" requis /><x-champ nom="postnom" libelle="Postnom" :valeur="$agent->postnom" /><x-champ nom="prenom" libelle="Prénom" :valeur="$agent->prenom" requis />
        <x-champ nom="sexe" libelle="Sexe" :options="['F' => 'Féminin', 'M' => 'Masculin']" vide="—" :valeur="$agent->sexe" /><x-champ nom="date_naissance" libelle="Né(e) le" type="date" :valeur="$agent->date_naissance" /><x-champ nom="lieu_naissance" libelle="À" :valeur="$agent->lieu_naissance" /><x-champ nom="etat_civil" libelle="État civil" :options="$A::ETATS_CIVILS" vide="—" :valeur="$agent->etat_civil" />
        <x-champ nom="telephone" libelle="Téléphone" type="tel" :valeur="$agent->telephone" /><x-champ nom="email" libelle="Adresse électronique" type="email" :valeur="$agent->email" /><x-champ nom="adresse" libelle="Adresse" :valeur="$agent->adresse" /><x-champ nom="personne_a_prevenir" libelle="Personne à prévenir" :valeur="$agent->personne_a_prevenir" />
        <x-champ nom="personnes_a_charge" libelle="Personnes à charge" type="number" min="0" max="30" :valeur="$agent->personnes_a_charge ?? 0" aide="Réduit l'IPR." /><x-champ nom="enfants_a_charge" libelle="dont enfants" type="number" min="0" max="30" :valeur="$agent->enfants_a_charge ?? 0" aide="Pour les allocations familiales." />
    </div></x-carte>
    <x-carte titre="Emploi"><div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3">
        <x-champ nom="categorie_agent_id" libelle="Catégorie" :options="$categories->pluck('libelle', 'id')" vide="Choisir…" :valeur="$agent->categorie_agent_id" requis aide="Elle donne le barème de paie." /><x-champ nom="fonction" libelle="Fonction" :valeur="$agent->fonction" /><x-champ nom="service_id" libelle="Service" :options="$services->pluck('nom', 'id')" vide="—" :valeur="$agent->service_id" /><x-champ nom="regime" libelle="Régime" :options="$A::REGIMES" :valeur="$agent->regime" requis aide="Un agent de l'État ne reçoit ici que ses primes." />
        <x-champ nom="date_embauche" libelle="Embauché(e) le" type="date" :valeur="$agent->date_embauche" /><x-champ nom="statut" libelle="Statut" :options="['actif' => 'En service', 'suspendu' => 'Suspendu']" :valeur="$agent->statut" aide="Un agent suspendu n'est pas payé." /><x-champ nom="numero_ordre" libelle="N° d'ordre professionnel" :valeur="$agent->numero_ordre" />
        <x-champ nom="user_id" libelle="Compte dans l'application" :options="$comptes->mapWithKeys(fn ($c) => [$c->id => $c->nom_complet])" vide="Aucun" :valeur="$agent->user_id" aide="Lui permet de voir ses bulletins." />
    </div></x-carte>
    <x-carte titre="Paie"><div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3">
        <x-champ nom="salaire_base" libelle="Salaire de base propre" type="number" min="0" step="any" :valeur="$agent->salaire_base" aide="Vide : celui de sa catégorie." /><x-champ nom="devise_salaire" libelle="Devise" :options="['CDF' => 'Francs congolais', 'USD' => 'Dollars']" :valeur="$agent->devise_salaire ?? 'CDF'" /><x-champ nom="numero_cnss" libelle="N° CNSS" :valeur="$agent->numero_cnss" />
        <fieldset class="text-sm"><legend class="font-medium mb-1">Prélèvements</legend>@foreach(['soumis_cnss' => 'Cotise à la CNSS', 'soumis_ipr' => 'Paie l\'IPR'] as $k => $v)<label class="flex items-center gap-2 min-h-[32px]"><input type="hidden" name="{{ $k }}" value="0"><input type="checkbox" name="{{ $k }}" value="1" @checked(old($k, $agent->{$k}))> {{ $v }}</label>@endforeach</fieldset>
        <x-champ nom="mode_paiement" libelle="Payé par" :options="$A::MODES_PAIEMENT" :valeur="$agent->mode_paiement" requis /><x-champ nom="banque" libelle="Banque" :valeur="$agent->banque" /><x-champ nom="numero_compte" libelle="N° de compte" :valeur="$agent->numero_compte" /><x-champ nom="numero_mobile_money" libelle="N° mobile money" type="tel" :valeur="$agent->numero_mobile_money" />
    </div><div class="mt-3"><x-champ nom="observations" libelle="Observations" type="textarea" :valeur="$agent->observations" /></div></x-carte>
    <div class="flex gap-2"><x-bouton>Enregistrer la fiche</x-bouton><x-bouton genre="clair" :lien="$agent->exists ? route('personnel.show', $agent) : route('personnel.index')">Annuler</x-bouton></div>
</form>
@endsection
