@extends('layouts.app')
@section('title', 'Plan de comptes')
@section('content')
@include('compta._onglets')
@php $tous = $comptes->flatten(); @endphp
<div class="grid lg:grid-cols-2 gap-4 items-start">
    <div>
        @if($peutEcrire)<x-carte titre="Ajouter un compte" aide="Ou renommer un compte existant en reprenant son numéro."><form method="POST" action="{{ route('compta.plan.store') }}" class="grid sm:grid-cols-3 gap-3 items-end">@csrf<x-champ nom="numero" libelle="Numéro" inputmode="numeric" requis /><x-champ nom="libelle" libelle="Intitulé" requis /><x-bouton>Enregistrer</x-bouton></form></x-carte>@endif
        @foreach($comptes as $classe => $groupe)<x-carte :titre="'Classe '.$classe.' — '.(\App\Support\PlanComptable::CLASSES[$classe] ?? '')" :nu="true"><table class="dpi-tableau"><tbody>@foreach($groupe as $c)<tr><td class="font-mono w-24"><a href="{{ route('compta.grand-livre', ['compte' => $c->numero]) }}" class="text-blue-700 hover:underline">{{ $c->numero }}</a></td><td>{{ $c->libelle }}</td></tr>@endforeach</tbody></table></x-carte>@endforeach
    </div>
    <x-carte titre="Où tombe chaque opération" aide="Le compte que l'application utilise pour chaque geste. À adapter au plan de votre comptable.">
        <form method="POST" action="{{ route('compta.plan.correspondances') }}">@csrf
            @foreach(\App\Support\PlanComptable::FLUX as $flux => [$defaut, $explication])
            <div class="flex flex-wrap items-center justify-between gap-2 py-1.5 border-b text-sm"><label for="fx-{{ $flux }}" class="flex-1 min-w-[12rem]">{{ $explication }}</label>
                @if($peutEcrire)<select id="fx-{{ $flux }}" name="flux[{{ $flux }}]" class="w-56 min-h-[40px] border rounded-lg px-2 bg-white">@foreach($tous as $c)<option value="{{ $c->numero }}" @selected($correspondances[$flux] === $c->numero)>{{ $c->numero }} — {{ $c->libelle }}</option>@endforeach</select>@else<span class="font-mono">{{ $correspondances[$flux] }}</span>@endif</div>
            @endforeach
            @if($peutEcrire)<x-bouton class="mt-3">Enregistrer les correspondances</x-bouton>@endif
        </form>
    </x-carte>
</div>
@endsection
