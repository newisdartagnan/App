{{-- Le corps du bulletin, le même à l'écran, sur papier et en PDF : rien que
     des tableaux, le moteur PDF ne connaît pas les mises en page modernes. --}}
@php
    $M = \App\Support\Montant::class; $A = \App\Models\Agent::class; $a = $b->agent;
    $lignes = $b->lignes->whereIn('sens', ['gain', 'retenue'])->where('code', '<>', 'ARRONDI');
    $patronales = $b->lignes->where('sens', 'patronale');
    $gains = $lignes->where('sens', 'gain')->sum(fn ($l) => $b->enDevise($l->montant));
    $retenues = $lignes->where('sens', 'retenue')->sum(fn ($l) => $b->enDevise($l->montant));
    $dec = $b->devise === 'CDF' ? 0 : 2; $net = (float) $b->net_devise; $arrondi = round($net - ($gains - $retenues), 2);
@endphp
<table class="bp-infos">
    <tr><th>Agent</th><td><strong>{{ $a?->nom_complet }}</strong></td><th>Bulletin</th><td>{{ $b->numero }}</td></tr>
    <tr><th>Matricule</th><td>{{ $a?->matricule }}</td><th>Période</th><td>{{ ucfirst($periode->libelleMois()) }}</td></tr>
    <tr><th>Fonction</th><td>{{ $b->fonction ?: '—' }}</td><th>Service</th><td>{{ $b->service?->nom ?? '—' }}</td></tr>
    <tr><th>Catégorie</th><td>{{ $b->categorie_libelle ?? '—' }}</td><th>Classification</th><td>{{ $b->grade_libelle ?? '—' }}</td></tr>
    <tr><th>N° CNSS</th><td>{{ $a?->numero_cnss ?: '—' }}</td><th>Embauche</th><td>{{ $a?->date_embauche?->format('d/m/Y') ?? '—' }}</td></tr>
    <tr><th>À charge</th><td>{{ (int) $a?->personnes_a_charge }} personne(s)</td><th>Jours payés</th><td>{{ $M::nombre($b->jours_payes) }} sur {{ $M::nombre($b->jours_ouvrables) }}</td></tr>
</table>
<p class="bp-base">Salaire de base&nbsp;: {{ $b->ecrire($b->salaire_base) }}</p>
<table class="bp-lignes">
    <thead><tr><th>Libellé</th><th style="width: 12%">Temps</th><th style="width: 14%">Taux</th><th style="width: 19%">Gains</th><th style="width: 19%">Retenues</th></tr></thead>
    <tbody>
    @foreach($lignes as $l)
    @php $tt = $l->tempsEtTaux($b); @endphp
    <tr><td>{{ $l->libelle }}</td><td class="n">{{ $tt ? $M::nombre($tt[0], 2) : '' }}</td><td class="n">{{ $tt ? $b->ecrire($tt[1]) : '' }}</td><td class="n">{{ $l->sens === 'gain' ? $b->ecrire($l->montant) : '' }}</td><td class="n">{{ $l->sens === 'retenue' ? $b->ecrire($l->montant) : '' }}</td></tr>
    @endforeach
    <tr class="bp-total"><td colspan="3">Totaux</td><td class="n">{{ $M::nombre($gains, $dec) }}</td><td class="n">{{ $M::nombre($retenues, $dec) }}</td></tr>
    </tbody>
</table>
<table class="bp-bas"><tr>
    <td style="width: 48%">
        <table class="bp-petit">
            <tr><th>Plafond CNSS</th><td>{{ $b->ecrire($b->base_cnss) }}</td></tr>
            <tr><th>Base imposable</th><td>{{ $b->ecrire($b->base_imposable) }}</td></tr>
            @if($arrondi != 0)<tr><th>Arrondi du net</th><td>{{ $arrondi > 0 ? '+' : '−' }}{{ $M::nombre(abs($arrondi), $dec) }}</td></tr>@endif
            @if($b->devise !== 'CDF')<tr><th>Taux de change</th><td>1 {{ $b->devise }} = {{ $M::nombre($b->taux_change, fmod((float) $b->taux_change, 1) == 0 ? 0 : 2) }} FC</td></tr>@endif
        </table>
    </td>
    <td>
        <table class="bp-net"><tr><th>Net à payer<br><span>{{ $b->monnaie() }}</span></th><td>{{ $M::nombre($net, $dec) }}</td></tr></table>
        @if($b->devise !== 'CDF')<p class="bp-note" style="text-align: right">soit {{ $M::fc($b->net) }}</p>@endif
    </td>
</tr></table>
<p class="bp-note">Payé par {{ mb_strtolower($A::MODES_PAIEMENT[$b->mode_paiement] ?? $b->mode_paiement) }}{{ $b->coordonnees_paiement ? ' — '.$b->coordonnees_paiement : '' }}{{ $b->paye_le ? ', le '.$b->paye_le->format('d/m/Y') : '' }}.
@if($patronales->isNotEmpty())<br>À la charge de l'hôpital, en plus du salaire&nbsp;: @foreach($patronales as $l){{ $l->libelle }} {{ $b->ecrire($l->montant) }}{{ $loop->last ? '.' : ' ; ' }}@endforeach @endif</p>
<table class="bp-signatures"><tr><td>Pour l'employeur</td><td>L'agent</td></tr></table>
