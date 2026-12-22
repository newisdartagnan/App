@extends('layouts.app')
@section('title', $ecriture ? 'Modifier '.$ecriture->numero : 'Nouvelle écriture')
@section('content')
@include('compta._onglets')
@php
    $lignes = old('lignes', $ecriture ? $ecriture->lignes->map(fn ($l) => ['compte' => $l->compte, 'libelle' => $l->libelle, 'debit' => (float) $l->debit ?: '', 'credit' => (float) $l->credit ?: ''])->all() : []);
    $lignes = array_pad(array_values($lignes), max(6, count($lignes) + 2), ['compte' => '', 'libelle' => '', 'debit' => '', 'credit' => '']);
@endphp
<x-carte :titre="$ecriture ? 'Modifier le brouillon '.$ecriture->numero : 'Nouvelle écriture'" aide="Pour ce que l'application ne sait pas : subvention reçue, emprunt, correction, à-nouveaux de l'année passée. Le total des débits doit égaler celui des crédits.">
    <form method="POST" action="{{ $ecriture ? route('compta.ecritures.update', $ecriture) : route('compta.ecritures.store') }}" id="form-ecriture">@csrf @if($ecriture) @method('PUT') @endif
        <div class="grid gap-3 sm:grid-cols-4 mb-4">
            <x-champ nom="date_ecriture" libelle="Date" type="date" :valeur="$ecriture?->date_ecriture ?? today()" requis />
            <x-champ nom="journal" libelle="Journal" :options="\Illuminate\Support\Arr::only(\App\Support\PlanComptable::JOURNAUX, ['OD', 'AN', 'AC', 'TR'])" :valeur="$ecriture?->journal ?? 'OD'" requis />
            <x-champ nom="libelle" libelle="Libellé" :valeur="$ecriture?->libelle" requis /><x-champ nom="piece" libelle="N° de pièce" :valeur="$ecriture?->piece" />
        </div>
        <datalist id="plan-comptes">@foreach($comptes as $c)<option value="{{ $c->numero }}">{{ $c->numero }} — {{ $c->libelle }}</option>@endforeach</datalist>
        <div class="overflow-x-auto"><table class="dpi-tableau" id="lignes-ecriture"><thead><tr><th>Compte</th><th>Libellé de la ligne</th><th class="num">Débit</th><th class="num">Crédit</th></tr></thead><tbody>
        @foreach($lignes as $i => $l)
        <tr>@foreach(['compte' => 'Compte', 'libelle' => 'Libellé', 'debit' => 'Débit', 'credit' => 'Crédit'] as $c => $nom)<td><label class="sr-only" for="l{{ $i }}-{{ $c }}">{{ $nom }}, ligne {{ $i + 1 }}</label><input id="l{{ $i }}-{{ $c }}" name="lignes[{{ $i }}][{{ $c }}]" value="{{ $l[$c] ?? '' }}" @if($c === 'compte') list="plan-comptes" autocomplete="off" @elseif($c !== 'libelle') type="number" step="0.01" min="0" data-sens="{{ $c }}" @endif class="w-full min-h-[44px] border rounded-lg px-3 bg-white {{ in_array($c, ['debit', 'credit']) ? 'text-right' : '' }}"></td>@endforeach</tr>
        @endforeach
        </tbody><tfoot><tr><td colspan="2" id="equilibre">Total</td><td class="num" id="total-debit">0</td><td class="num" id="total-credit">0</td></tr></tfoot></table></div>
        <x-bouton class="mt-3">Enregistrer le brouillon</x-bouton>
    </form>
</x-carte>
<script>
(function () {
    const form = document.getElementById('form-ecriture');
    const corps = form.querySelector('tbody');
    const nombre = (n) => n.toLocaleString('fr-FR', { maximumFractionDigits: 2 });
    function totaliser() {
        const t = { debit: 0, credit: 0 };
        corps.querySelectorAll('[data-sens]').forEach((c) => { t[c.dataset.sens] += parseFloat(c.value) || 0; });
        document.getElementById('total-debit').textContent = nombre(t.debit);
        document.getElementById('total-credit').textContent = nombre(t.credit);
        const ecart = Math.round((t.debit - t.credit) * 100) / 100;
        document.getElementById('equilibre').textContent = ecart === 0 ? 'Total — équilibré' : 'Total — il manque ' + nombre(Math.abs(ecart)) + ' au ' + (ecart > 0 ? 'crédit' : 'débit');
        // Une ligne vide reste toujours disponible en bas.
        const lignes = corps.rows, derniere = lignes[lignes.length - 1];
        if ([...derniere.querySelectorAll('input')].some((c) => c.value) && lignes.length < 60) {
            const n = derniere.cloneNode(true), i = lignes.length;
            n.querySelectorAll('input').forEach((c) => { c.value = ''; c.name = c.name.replace(/\[\d+\]/, '[' + i + ']'); c.id = c.id.replace(/^l\d+/, 'l' + i); });
            n.querySelectorAll('label').forEach((l) => { l.htmlFor = l.htmlFor.replace(/^l\d+/, 'l' + i); });
            corps.appendChild(n);
        }
    }
    corps.addEventListener('input', totaliser);
    totaliser();
})();
</script>
@endsection
