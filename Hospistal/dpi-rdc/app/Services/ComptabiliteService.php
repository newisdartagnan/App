<?php

namespace App\Services;

use App\Models\ClotureFinanciere;
use App\Models\CompteComptable;
use App\Models\CompteTresorerie;
use App\Models\Ecriture;
use App\Models\Immobilisation;
use App\Support\PlanComptable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * La comptabilité générale, tenue à partir de ce que l'hôpital fait déjà.
 *
 * Personne ne ressaisit rien : factures, avoirs, encaissements, acomptes,
 * règlements d'assurances, réceptions du dépôt, dépenses, paie et
 * amortissements deviennent des écritures en partie double. Les ventes et
 * les encaissements sont centralisés par jour — dix lignes au lieu de mille ;
 * les dépenses et les transferts gardent chacun leur écriture.
 *
 * Tant qu'un mois est ouvert, ses écritures automatiques se recalculent : ce
 * sont des écritures provisoires. À la clôture du mois elles se figent. Ce que
 * le comptable ajoute à la main, lui, ne se recalcule jamais.
 */
class ComptabiliteService
{
    /** @var array<string, string> */
    private array $correspondances = [];

    /** @var array<int, array<string, mixed>> */
    private array $tampon = [];

    /** @var array<string, true> mois clôturés */
    private array $clos = [];

    /** @var array<string, true> écritures automatiques déjà figées */
    private array $figees = [];

    /** @var Collection<int, CompteTresorerie> */
    private Collection $tresoreries;

    public function __construct(private readonly ParametreService $parametres) {}

    // ══════════════════════════════════════════════════════════════
    // Correspondances
    // ══════════════════════════════════════════════════════════════

    /** @return array<string, string> flux => numéro de compte */
    public function correspondances(): array
    {
        $defaut = array_map(fn ($f) => $f[0], PlanComptable::FLUX);

        return array_merge($defaut, array_intersect_key((array) $this->parametres->lire('compta_correspondances', []), $defaut));
    }

    public function regler(array $correspondances): void
    {
        $this->parametres->ecrire('compta_correspondances', array_filter($correspondances));
    }

    private function compte(string $flux): string
    {
        return $this->correspondances[$flux] ?? $this->correspondances['attente'];
    }

    // ══════════════════════════════════════════════════════════════
    // Écritures automatiques
    // ══════════════════════════════════════════════════════════════

    /**
     * Refait les écritures automatiques de tous les mois ouverts.
     *
     * @return array{ecritures: int, lignes: int}
     */
    public function comptabiliser(): array
    {
        return DB::transaction(function () {
            // Deux recalculs en même temps doubleraient les livres.
            DB::statement("SELECT pg_advisory_xact_lock(hashtext('dpi.comptabilite'))");

            $this->correspondances = $this->correspondances();
            $this->tampon = [];
            $this->clos = array_fill_keys(ClotureFinanciere::pluck('mois')->all(), true);

            $this->tresoreries = CompteTresorerie::orderBy('created_at')->get();

            DB::table('ecritures')->where('est_automatique', true)->where('statut', 'brouillon')->delete();
            $this->figees = array_fill_keys(DB::table('ecritures')->where('est_automatique', true)->pluck('numero')->all(), true);

            $this->soldesInitiaux();
            $this->ventes();
            $this->avoirs();
            $this->encaissements();
            $this->rejetsAbandonnes();
            $this->receptions();
            $this->depenses();
            $this->transferts();
            $this->paies();
            $this->immobilisations();

            $bilan = $this->enregistrer();
            $this->parametres->ecrire('compta_derniere', now()->toDateTimeString());

            return $bilan;
        });
    }

    public function derniereMiseAJour(): ?Carbon
    {
        $le = $this->parametres->lire('compta_derniere');

        return $le ? Carbon::parse($le) : null;
    }

    /** À la clôture d'un mois : on recalcule une dernière fois, puis on fige. */
    public function figer(Carbon $mois): void
    {
        $fin = $mois->copy()->endOfMonth()->toDateString();
        $brouillons = Ecriture::where('est_automatique', false)->where('statut', 'brouillon')->where('date_ecriture', '<=', $fin)->count();
        if ($brouillons > 0) {
            throw new \RuntimeException("{$brouillons} écriture(s) saisie(s) à la main attendent d'être validées ou supprimées avant la clôture.");
        }

        $this->comptabiliser();
        DB::table('ecritures')->where('est_automatique', true)->where('statut', 'brouillon')
            ->whereBetween('date_ecriture', [$mois->copy()->startOfMonth()->toDateString(), $fin])
            ->update(['statut' => 'validee', 'validee_par' => auth()->id(), 'validee_at' => now(), 'updated_at' => now()]);
    }

    private function premierJourOuvert(string $date): string
    {
        $jour = Carbon::parse($date);
        while (! $this->ouvert($jour->toDateString())) {
            $jour = $jour->startOfMonth()->addMonth();
        }

        return $jour->toDateString();
    }

    private function ouvert(string $date): bool
    {
        return ! isset($this->clos[substr($date, 0, 7)]);
    }

    /**
     * Met une écriture en attente d'enregistrement. Les lignes d'un même
     * compte et d'un même tiers se cumulent ; un écart éventuel se voit, il
     * ne se cache pas.
     *
     * Une pièce datée d'un mois déjà clôturé — une réception saisie en
     * retard — passe au premier jour ouvert : elle ne se perd pas. Les
     * centralisations d'un jour clôturé, elles, sont déjà dans les livres.
     *
     * @param  array<int, array{0: string, 1: float, 2: float, 3?: ?string, 4?: ?string, 5?: ?string}>  $lignes  compte, débit, crédit, type de tiers, tiers, libellé
     */
    private function ecrire(string $numero, string $journal, string $date, string $libelle, array $lignes, ?string $piece = null): void
    {
        if (isset($this->figees[$numero])) {
            return;
        }
        if (! $this->ouvert($date)) {
            if ($piece === null) {
                return;
            }
            $date = $this->premierJourOuvert($date);
        }

        $cumul = [];
        foreach ($lignes as $l) {
            $l += [3 => null, 4 => null, 5 => null];
            $sens = $l[1] >= 0 && $l[2] == 0 ? 'D' : 'C';
            $cle = implode('|', [$l[0], $sens, $l[3], $l[4], $l[5]]);
            $cumul[$cle] ??= ['compte' => $l[0], 'tiers_type' => $l[3], 'tiers_id' => $l[4], 'libelle' => $l[5], 'debit' => 0.0, 'credit' => 0.0];
            $cumul[$cle]['debit'] += $l[1];
            $cumul[$cle]['credit'] += $l[2];
        }

        $propres = [];
        foreach ($cumul as $l) {
            // Un avoir supérieur aux ventes du jour donne un solde négatif :
            // il change de côté, une ligne n'est jamais négative.
            $net = round($l['debit'], 2) - round($l['credit'], 2);
            if ($l['debit'] < 0 || $l['credit'] < 0) {
                $l['debit'] = max(0, $net);
                $l['credit'] = max(0, -$net);
            }
            $l['debit'] = round($l['debit'], 2);
            $l['credit'] = round($l['credit'], 2);
            if ($l['debit'] > 0 || $l['credit'] > 0) {
                $propres[] = $l;
            }
        }

        $ecart = round(array_sum(array_column($propres, 'debit')) - array_sum(array_column($propres, 'credit')), 2);
        if (abs($ecart) >= 0.01) {
            $propres[] = ['compte' => $this->compte('ecart'), 'tiers_type' => null, 'tiers_id' => null, 'libelle' => 'Écart d\'arrondi',
                'debit' => max(0, -$ecart), 'credit' => max(0, $ecart)];
        }
        if ($propres !== []) {
            $this->tampon[] = compact('numero', 'journal', 'date', 'libelle', 'piece') + ['lignes' => $propres];
        }
    }

    /** @return array{ecritures: int, lignes: int} */
    private function enregistrer(): array
    {
        $connus = CompteComptable::pluck('numero')->flip();
        $entetes = [];
        $lignes = [];
        $maintenant = now();

        foreach ($this->tampon as $e) {
            $id = (string) Str::uuid();
            $entetes[] = [
                'id' => $id, 'numero' => $e['numero'], 'journal' => $e['journal'], 'date_ecriture' => $e['date'],
                'libelle' => Str::limit($e['libelle'], 250), 'piece' => $e['piece'], 'est_automatique' => true, 'statut' => 'brouillon',
                'created_at' => $maintenant, 'updated_at' => $maintenant,
            ];
            foreach ($e['lignes'] as $i => $l) {
                $lignes[] = [
                    'id' => (string) Str::uuid(), 'ecriture_id' => $id, 'ordre' => $i + 1,
                    'compte' => $connus->has($l['compte']) ? $l['compte'] : PlanComptable::FLUX['attente'][0],
                    'tiers_type' => $l['tiers_type'], 'tiers_id' => $l['tiers_id'],
                    'libelle' => $l['libelle'] ? Str::limit($l['libelle'], 250) : null, 'debit' => $l['debit'], 'credit' => $l['credit'],
                ];
            }
        }
        foreach (array_chunk($entetes, 1000) as $lot) {
            DB::table('ecritures')->insert($lot);
        }
        foreach (array_chunk($lignes, 1000) as $lot) {
            DB::table('lignes_ecriture')->insert($lot);
        }
        $this->tampon = [];

        return ['ecritures' => count($entetes), 'lignes' => count($lignes)];
    }

    private const TAUX = 'COALESCE(NULLIF(f.taux_change, 0), 1)';

    private const ASSUREUR = '(SELECT t.assurance_id FROM facture_tiers_payant t WHERE t.facture_id = f.id AND t.part_assurance > 0 LIMIT 1)';

    private function patient(bool $assure): string
    {
        return $this->compte($assure ? 'ticket_moderateur' : 'patient_payant');
    }

    /** Une écriture par jour : qui doit, et pour quelles prestations. */
    private function ventes(): void
    {
        $factures = fn () => DB::table('factures AS f')->where('f.statut', '<>', 'brouillon')->selectRaw('f.date_facture::date AS jour')->groupBy('jour');
        $jours = [];

        foreach ($factures()->selectRaw("f.type_prise_en_charge = 'assurance' AS assure, SUM(f.patient_part * ".self::TAUX.') AS total')->groupBy('assure')->get() as $r) {
            $jours[$r->jour][] = [$this->patient((bool) $r->assure), (float) $r->total, 0.0];
        }
        foreach ($factures()->where('f.assurance_part', '>', 0)->selectRaw(self::ASSUREUR.' AS assurance, SUM(f.assurance_part * '.self::TAUX.') AS total')->groupBy('assurance')->get() as $r) {
            $jours[$r->jour][] = [$this->compte('assurance'), (float) $r->total, 0.0, 'assurance', $r->assurance];
        }
        foreach ($factures()->join('lignes_facture AS l', 'l.facture_id', '=', 'f.id')->selectRaw('l.type, SUM(l.total_ligne * '.self::TAUX.') AS total')->groupBy('l.type')->get() as $r) {
            $jours[$r->jour][] = [$this->compteVente($r->type), 0.0, (float) $r->total];
        }

        foreach ($jours as $jour => $lignes) {
            $this->ecrire('VT-'.$jour, 'VT', $jour, 'Production du '.Carbon::parse($jour)->format('d/m/Y'), $lignes);
        }
    }

    private function compteVente(?string $type): string
    {
        return $this->compte(isset(PlanComptable::FLUX['vente_'.$type]) ? 'vente_'.$type : 'vente_autre');
    }

    /** Ce que les avoirs et remises reprennent, à leur date. */
    private function avoirs(): void
    {
        $taux = 'COALESCE(NULLIF(a.taux_change, 0), 1)';
        $avoirs = fn () => DB::table('avoirs AS a')->join('factures AS f', 'f.id', '=', 'a.facture_id')->selectRaw('a.date_avoir::date AS jour')->groupBy('jour');
        $jours = [];

        // Le produit repris, ligne par ligne ; à défaut de ligne, « autres ».
        foreach (DB::table('lignes_avoir AS la')->join('avoirs AS a', 'a.id', '=', 'la.avoir_id')->leftJoin('lignes_facture AS l', 'l.id', '=', 'la.ligne_facture_id')
            ->selectRaw("a.date_avoir::date AS jour, l.type, SUM(la.montant * {$taux}) AS total")->groupBy('jour', 'l.type')->get() as $r) {
            $jours[$r->jour][] = [$this->compteVente($r->type), (float) $r->total, 0.0];
        }
        foreach ($avoirs()->selectRaw("f.type_prise_en_charge = 'assurance' AS assure, SUM(a.montant_patient * {$taux}) AS total, SUM(a.credit_patient * {$taux}) AS credit")->groupBy('assure')->get() as $r) {
            $jours[$r->jour][] = [$this->patient((bool) $r->assure), 0.0, (float) $r->total];
            if ((float) $r->credit > 0) {
                // Le trop-perçu devient un crédit au nom du patient.
                $jours[$r->jour][] = [$this->patient((bool) $r->assure), (float) $r->credit, 0.0];
                $jours[$r->jour][] = [$this->compte('acompte_patient'), 0.0, (float) $r->credit];
            }
        }
        foreach ($avoirs()->where('a.montant_assurance', '>', 0)->selectRaw(self::ASSUREUR." AS assurance, SUM(a.montant_assurance * {$taux}) AS total")->groupBy('assurance')->get() as $r) {
            $jours[$r->jour][] = [$this->compte('assurance'), 0.0, (float) $r->total, 'assurance', $r->assurance];
        }

        foreach ($jours as $jour => $lignes) {
            $this->ecrire('AV-'.$jour, 'AV', $jour, 'Avoirs et remises du '.Carbon::parse($jour)->format('d/m/Y'), $lignes);
        }
    }

    /**
     * Le compte de trésorerie où arrive un mode de paiement — la même règle
     * que la gestion financière, pour que les deux soldes se rejoignent.
     *
     * @return array{0: string, 1: ?string, 2: ?string} compte, type de tiers, tiers
     */
    private function tresorerie(string $mode, string $jour): array
    {
        $c = $this->tresoreries->first(fn ($c) => in_array($mode, (array) $c->modes_paiement, true));

        if (! $c) {
            return [$this->compte('attente'), null, null];
        }
        // Avant la date du solde de départ, l'argent est déjà dans ce solde.
        if ($c->date_solde_initial && $jour < $c->date_solde_initial->toDateString()) {
            return [$this->compte('report'), null, null];
        }

        return [$this->compte('tresorerie_'.$c->type), 'tresorerie', $c->id];
    }

    private function soldesInitiaux(): void
    {
        foreach (CompteTresorerie::where('solde_initial', '<>', 0)->get() as $c) {
            $date = ($c->date_solde_initial ?? $c->created_at ?? now())->toDateString();
            $solde = (float) $c->solde_initial;
            $this->ecrire('AN-TRESO-'.substr($c->id, 0, 8), 'AN', $date, 'Solde de départ — '.$c->nom, [
                [$this->compte('tresorerie_'.$c->type), max(0, $solde), max(0, -$solde), 'tresorerie', $c->id],
                [$this->compte('report'), max(0, -$solde), max(0, $solde)],
            ]);
        }
    }

    /** Guichet, acomptes, imputations, remboursements et assurances : une écriture par jour. */
    private function encaissements(): void
    {
        $jours = [];

        foreach (DB::table('paiements AS p')->join('factures AS f', 'f.id', '=', 'p.facture_id')
            ->selectRaw("p.date_paiement::date AS jour, p.mode_paiement AS mode, f.type_prise_en_charge = 'assurance' AS assure, SUM(p.montant_cdf) AS total")
            ->groupBy('jour', 'mode', 'assure')->get() as $r) {
            [$compte, $type, $tiers] = $this->tresorerie($r->mode, $r->jour);
            $jours[$r->jour][] = [$compte, (float) $r->total, 0.0, $type, $tiers];
            $jours[$r->jour][] = [$this->patient((bool) $r->assure), 0.0, (float) $r->total];
        }

        // Un crédit né d'un avoir n'est pas de l'argent reçu.
        foreach (DB::table('cautions')->where('type', '<>', 'avoir')->selectRaw('created_at::date AS jour, mode_paiement AS mode, SUM(montant_cdf) AS total')->groupBy('jour', 'mode')->get() as $r) {
            [$compte, $type, $tiers] = $this->tresorerie($r->mode, $r->jour);
            $jours[$r->jour][] = [$compte, (float) $r->total, 0.0, $type, $tiers];
            $jours[$r->jour][] = [$this->compte('acompte_patient'), 0.0, (float) $r->total];
        }

        foreach (DB::table('cautions')->where('montant_rembourse_cdf', '>', 0)->whereNotNull('rembourse_le')
            ->selectRaw("rembourse_le::date AS jour, CASE WHEN mode_paiement = 'avoir' THEN 'especes' ELSE mode_paiement END AS mode, SUM(montant_rembourse_cdf) AS total")->groupBy('jour', 'mode')->get() as $r) {
            [$compte, $type, $tiers] = $this->tresorerie($r->mode, $r->jour);
            $jours[$r->jour][] = [$this->compte('acompte_patient'), (float) $r->total, 0.0];
            $jours[$r->jour][] = [$compte, 0.0, (float) $r->total, $type, $tiers];
        }

        foreach (DB::table('reglements_convention AS r')->join('factures_convention AS f', 'f.id', '=', 'r.facture_convention_id')
            ->selectRaw('r.date_reglement::date AS jour, r.mode_paiement AS mode_reglement, f.assurance_id AS assurance, SUM(ROUND(r.montant * '.self::TAUX.', 2)) AS total')
            ->groupBy('jour', 'mode_reglement', 'assurance')->get() as $r) {
            [$compte, $type, $tiers] = $this->tresorerie($r->mode_reglement, $r->jour);
            $jours[$r->jour][] = [$compte, (float) $r->total, 0.0, $type, $tiers];
            $jours[$r->jour][] = [$this->compte('assurance'), 0.0, (float) $r->total, 'assurance', $r->assurance];
        }

        foreach ($jours as $jour => $lignes) {
            $this->ecrire('TR-'.$jour, 'TR', $jour, 'Encaissements du '.Carbon::parse($jour)->format('d/m/Y'), $lignes);
        }

        $jours = [];
        foreach (DB::table('imputations_acompte AS i')->join('factures AS f', 'f.id', '=', 'i.facture_id')
            ->selectRaw("i.created_at::date AS jour, f.type_prise_en_charge = 'assurance' AS assure, SUM(i.montant_cdf) AS total")->groupBy('jour', 'assure')->get() as $r) {
            $jours[$r->jour][] = [$this->compte('acompte_patient'), (float) $r->total, 0.0];
            $jours[$r->jour][] = [$this->patient((bool) $r->assure), 0.0, (float) $r->total];
        }
        foreach ($jours as $jour => $lignes) {
            $this->ecrire('IM-'.$jour, 'OD', $jour, 'Acomptes imputés le '.Carbon::parse($jour)->format('d/m/Y'), $lignes);
        }
    }

    /** Un rejet qu'on renonce à contester est une créance perdue. */
    private function rejetsAbandonnes(): void
    {
        foreach (DB::table('rejets_convention AS r')->join('factures_convention AS f', 'f.id', '=', 'r.facture_convention_id')
            ->where('r.statut', 'abandonne')
            ->selectRaw('r.id, COALESCE(r.traite_le::date, r.date_rejet) AS jour, f.numero, f.assurance_id, ROUND(r.montant * '.self::TAUX.', 2) AS total')->get() as $r) {
            $this->ecrire('RJ-'.substr($r->id, 0, 13), 'OD', $r->jour, "Rejet abandonné — bordereau {$r->numero}", [
                [$this->compte('perte_creance'), (float) $r->total, 0.0],
                [$this->compte('assurance'), 0.0, (float) $r->total, 'assurance', $r->assurance_id],
            ], $r->numero);
        }
    }

    private function receptions(): void
    {
        foreach (DB::table('receptions_stock AS r')->leftJoin('fournisseurs AS f', 'f.id', '=', 'r.fournisseur_id')
            ->whereIn('r.origine', ['achat', 'don'])->where('r.montant_total', '>', 0)
            ->selectRaw('r.numero, r.date_reception AS jour, r.origine, r.fournisseur_id, f.nom, ROUND(r.montant_total * r.taux_change, 2) AS total')->get() as $r) {
            $achat = $r->origine === 'achat';
            $this->ecrire('AC-'.$r->numero, 'AC', $r->jour, ($achat ? 'Achat ' : 'Don ').$r->numero.($r->nom ? ' — '.$r->nom : ''), [
                [$this->compte('achat_stock'), (float) $r->total, 0.0],
                $achat ? [$this->compte('fournisseur'), 0.0, (float) $r->total, 'fournisseur', $r->fournisseur_id]
                    : [$this->compte('don_recu'), 0.0, (float) $r->total],
            ], $r->numero);
        }
    }

    /**
     * Une dépense compte deux fois : à l'approbation, l'hôpital la doit ; au
     * paiement, il ne la doit plus. Celles qui soldent une réception ou une
     * paie sont déjà dues : seul leur paiement s'écrit.
     */
    private function depenses(): void
    {
        $origines = ['paie' => 'net_a_payer', 'cnss' => 'cnss', 'ipr' => 'ipr', 'inpp' => 'inpp_onem', 'onem' => 'inpp_onem', 'avance' => 'avance_salaire', 'retenue' => 'retenue_tiers'];
        $biens = Immobilisation::whereNotNull('depense_id')->get(['depense_id', 'categorie'])->keyBy('depense_id');
        $comptes = $this->tresoreries->keyBy('id');

        $depenses = DB::table('depenses AS d')->join('rubriques_depense AS r', 'r.id', '=', 'd.rubrique_id')
            ->leftJoin('receptions_stock AS s', 's.id', '=', 'd.reception_id')
            ->whereIn('d.statut', ['approuvee', 'payee'])
            ->selectRaw('d.id, d.numero, d.libelle, d.beneficiaire, d.montant, d.montant_cdf, d.approuvee_at::date AS approuvee, d.payee_at::date AS payee, d.statut, d.origine,
                d.reception_id, d.fournisseur_id, d.compte_tresorerie_id, d.date_depense, r.compte_comptable, s.taux_change AS taux_reception, s.fournisseur_id AS fournisseur_reception')
            ->orderBy('d.numero')->get();

        foreach ($depenses as $d) {
            $montant = (float) $d->montant_cdf;
            $libelle = $d->numero.' — '.$d->libelle;

            if ($d->reception_id) {
                $du = round((float) $d->montant * (float) ($d->taux_reception ?: 1), 2);
                $contrepartie = [
                    [$this->compte('fournisseur'), $du, 0.0, 'fournisseur', $d->fournisseur_reception ?? $d->fournisseur_id],
                    [$this->compte('change'), max(0, round($montant - $du, 2)), max(0, round($du - $montant, 2))],
                ];
            } elseif ($d->origine) {
                $contrepartie = [[$this->compte($origines[$d->origine] ?? 'charge_a_payer'), $montant, 0.0]];
            } else {
                $tiers = $d->fournisseur_id ? ['fournisseur', $d->fournisseur_id] : [null, null];
                $charge = $biens->get($d->id)?->compteActif() ?? $d->compte_comptable ?? $this->compte('charge_defaut');
                $this->ecrire('DA-'.$d->numero, 'AC', $d->approuvee ?? $d->date_depense, $libelle, [
                    [$charge, $montant, 0.0], [$this->compte('charge_a_payer'), 0.0, $montant, ...$tiers],
                ], $d->numero);
                $contrepartie = [[$this->compte('charge_a_payer'), $montant, 0.0, ...$tiers]];
            }

            if ($d->statut === 'payee' && $d->payee) {
                $compte = $comptes->get($d->compte_tresorerie_id);
                $this->ecrire('DP-'.$d->numero, 'TR', $d->payee, 'Paiement '.$libelle, [
                    ...$contrepartie,
                    [$compte ? $this->compte('tresorerie_'.$compte->type) : $this->compte('attente'), 0.0, $montant, $compte ? 'tresorerie' : null, $compte?->id],
                ], $d->numero);
            }
        }
    }

    private function transferts(): void
    {
        $comptes = $this->tresoreries->keyBy('id');
        foreach (DB::table('transferts_tresorerie')->get() as $t) {
            $de = $comptes->get($t->compte_source_id);
            $vers = $comptes->get($t->compte_destination_id);
            $this->ecrire('TF-'.$t->numero, 'TR', $t->date_transfert, "Transfert de {$de?->nom} vers {$vers?->nom}", [
                [$this->compte('tresorerie_'.$vers->type), (float) $t->montant_cdf, 0.0, 'tresorerie', $vers->id],
                [$this->compte('tresorerie_'.$de->type), 0.0, (float) $t->montant_cdf, 'tresorerie', $de->id],
            ], $t->numero);
        }
    }

    /** Une écriture par paie validée, les salaires bruts détaillés par catégorie. */
    private function paies(): void
    {
        foreach (DB::table('periodes_paie')->whereIn('statut', ['validee', 'payee'])->get() as $p) {
            // La charge appartient au mois travaillé, si ses livres sont
            // encore ouverts ; sinon au jour de la validation.
            $fin = Carbon::createFromFormat('Y-m-d', $p->mois.'-01')->endOfMonth()->toDateString();
            $validee = substr($p->validee_at, 0, 10);
            $date = $validee > $fin && $this->ouvert($fin) ? $fin : $validee;

            $lignes = [];
            foreach (DB::table('bulletins_paie')->where('periode_paie_id', $p->id)->groupBy('categorie_libelle')->orderBy('categorie_libelle')
                ->selectRaw('categorie_libelle, SUM(brut) AS brut')->get() as $c) {
                $lignes[] = [$this->compte('salaires'), (float) $c->brut, 0.0, null, null, $c->categorie_libelle ?? 'Sans catégorie'];
            }
            $t = DB::table('bulletins_paie')->where('periode_paie_id', $p->id)->selectRaw('SUM(cnss_agent) AS ca, SUM(cnss_patronale) AS cp, SUM(ipr) AS ipr, SUM(inpp + onem) AS taxes, SUM(avances) AS avances, SUM(autres_retenues) AS autres, SUM(net) AS net')->first();
            $reverser = (float) DB::table('lignes_bulletin AS l')->join('bulletins_paie AS b', 'b.id', '=', 'l.bulletin_paie_id')
                ->join('rubriques_paie AS r', 'r.id', '=', 'l.rubrique_paie_id')
                ->where('b.periode_paie_id', $p->id)->where('l.sens', 'retenue')->where('r.a_reverser', true)->sum('l.montant');

            $this->ecrire('PA-'.$p->mois, 'PA', $date, 'Paie de '.Carbon::parse($p->mois.'-01')->locale('fr')->translatedFormat('F Y'), [
                ...$lignes,
                [$this->compte('charges_sociales'), (float) $t->cp, 0.0],
                [$this->compte('taxes_salaires'), (float) $t->taxes, 0.0],
                [$this->compte('net_a_payer'), 0.0, (float) $t->net],
                [$this->compte('cnss'), 0.0, (float) $t->ca + (float) $t->cp],
                [$this->compte('ipr'), 0.0, (float) $t->ipr],
                [$this->compte('inpp_onem'), 0.0, (float) $t->taxes],
                [$this->compte('avance_salaire'), 0.0, (float) $t->avances],
                [$this->compte('retenue_tiers'), 0.0, $reverser],
                [$this->compte('retenue_interne'), 0.0, (float) $t->autres - $reverser],
            ], 'PAIE-'.$p->mois);
        }
    }

    /**
     * Biens repris au patrimoine, dotations mensuelles, sorties.
     *
     * La dotation d'un mois est l'amortissement cumulé à sa fin, moins ce que
     * les mois précédents ont déjà pris : un bien enregistré en retard se
     * rattrape sur le premier mois ouvert.
     */
    private function immobilisations(): void
    {
        $biens = Immobilisation::orderBy('code')->get();
        if ($biens->isEmpty()) {
            return;
        }

        foreach ($biens as $b) {
            if (! $b->depense_id) {
                $this->ecrire('IMMO-'.$b->code, 'OD', $b->date_acquisition->toDateString(), 'Bien repris au patrimoine — '.$b->designation, [
                    [$b->compteActif(), (float) $b->valeur, 0.0, null, null, $b->code],
                    [$this->compte('report'), 0.0, (float) $b->valeur],
                ], $b->code);
            }
            if ($b->date_sortie) {
                $cumul = $b->amortissementCumule($b->date_sortie);
                $this->ecrire('IMMO-SORTIE-'.$b->code, 'OD', $b->date_sortie->toDateString(), 'Sortie du bien — '.$b->designation, [
                    ...($cumul > 0 ? [[$b->compteAmortissement(), $cumul, 0.0, null, null, $b->code]] : []),
                    [$this->compte('sortie_bien'), round((float) $b->valeur - $cumul, 2), 0.0],
                    [$b->compteActif(), 0.0, (float) $b->valeur, null, null, $b->code],
                ], $b->code);
            }
        }

        // Ce que les mois clôturés ont déjà doté, compte par compte.
        $dote = DB::table('lignes_ecriture AS l')->join('ecritures AS e', 'e.id', '=', 'l.ecriture_id')
            ->where('e.journal', 'AM')->where('e.est_automatique', true)->groupBy('l.compte')
            ->selectRaw('l.compte, SUM(l.credit) - SUM(l.debit) AS total')->pluck('total', 'compte')->map(fn ($t) => (float) $t)->all();

        $dernier = now()->startOfMonth()->subMonth();
        for ($m = $biens->min('date_acquisition')->copy()->startOfMonth(); $m->lte($dernier); $m->addMonth()) {
            $fin = $m->copy()->endOfMonth();
            if (! $this->ouvert($fin->toDateString())) {
                continue;
            }
            $lignes = [];
            foreach ($biens->filter(fn ($b) => $b->compteAmortissement())->groupBy(fn ($b) => $b->compteAmortissement()) as $compte => $groupe) {
                $cible = round($groupe->sum(fn ($b) => $b->amortissementCumule($fin)), 2);
                $dotation = round($cible - ($dote[$compte] ?? 0), 2);
                if ($dotation > 0) {
                    $lignes[] = [$this->compte('amortissement'), $dotation, 0.0];
                    $lignes[] = [(string) $compte, 0.0, $dotation];
                    $dote[$compte] = $cible;
                }
            }
            $this->ecrire('AM-'.$m->format('Y-m'), 'AM', $fin->toDateString(), 'Amortissements de '.$m->copy()->locale('fr')->translatedFormat('F Y'), $lignes);
        }
    }

    // ══════════════════════════════════════════════════════════════
    // Écritures du comptable
    // ══════════════════════════════════════════════════════════════

    /** @param  array<int, array{compte: string, libelle?: ?string, debit?: mixed, credit?: mixed}>  $lignes */
    public function saisir(string $date, string $journal, string $libelle, ?string $piece, array $lignes, ?Ecriture $ecriture = null): Ecriture
    {
        app(FinanceService::class)->verifierPeriodeOuverte($date);

        $propres = [];
        foreach ($lignes as $l) {
            $debit = round((float) ($l['debit'] ?? 0), 2);
            $credit = round((float) ($l['credit'] ?? 0), 2);
            if (blank($l['compte'] ?? null) || ($debit <= 0 && $credit <= 0)) {
                continue;
            }
            if ($debit > 0 && $credit > 0) {
                throw new \RuntimeException('Une ligne va au débit ou au crédit, pas aux deux (compte '.$l['compte'].').');
            }
            $propres[] = ['compte' => $l['compte'], 'libelle' => $l['libelle'] ?? null, 'debit' => $debit, 'credit' => $credit];
        }
        if (count($propres) < 2) {
            throw new \RuntimeException('Une écriture demande au moins deux lignes.');
        }
        $ecart = round(array_sum(array_column($propres, 'debit')) - array_sum(array_column($propres, 'credit')), 2);
        if (abs($ecart) >= 0.01) {
            throw new \RuntimeException('L\'écriture n\'est pas équilibrée : '.number_format(abs($ecart), 2, ',', ' ').' FC de trop au '.($ecart > 0 ? 'débit' : 'crédit').'.');
        }

        return DB::transaction(function () use ($date, $journal, $libelle, $piece, $propres, $ecriture) {
            $entete = ['date_ecriture' => $date, 'journal' => $journal, 'libelle' => $libelle, 'piece' => $piece];
            if ($ecriture) {
                $ecriture->update($entete);
                $ecriture->lignes()->delete();
            } else {
                $ecriture = Ecriture::create([...$entete, 'numero' => app(FinanceService::class)->numero('OD', 'ecritures'), 'est_automatique' => false, 'statut' => 'brouillon', 'saisie_par' => auth()->id()]);
            }
            foreach ($propres as $i => $l) {
                $ecriture->lignes()->create([...$l, 'ordre' => $i + 1]);
            }

            return $ecriture->fresh('lignes');
        });
    }

    public function valider(Ecriture $ecriture): void
    {
        if ($ecriture->est_automatique) {
            throw new \RuntimeException('Les écritures automatiques se valident à la clôture du mois.');
        }
        if ($ecriture->statut === 'validee') {
            throw new \RuntimeException('Cette écriture est déjà validée.');
        }
        app(FinanceService::class)->verifierPeriodeOuverte($ecriture->date_ecriture);
        $ecriture->update(['statut' => 'validee', 'validee_par' => auth()->id(), 'validee_at' => now()]);
    }

    /** L'écriture inverse, à la date du jour : on corrige sans effacer. */
    public function extourner(Ecriture $ecriture): Ecriture
    {
        if ($ecriture->est_automatique) {
            throw new \RuntimeException('Une écriture automatique se corrige à sa source : la facture, la dépense ou la paie.');
        }
        if ($ecriture->statut !== 'validee') {
            throw new \RuntimeException('Une écriture en brouillon se modifie ou se supprime ; on n\'extourne que ce qui est validé.');
        }
        if (Ecriture::where('extourne_id', $ecriture->id)->exists()) {
            throw new \RuntimeException('Cette écriture a déjà été extournée.');
        }

        return DB::transaction(function () use ($ecriture) {
            $inverse = $this->saisir(today()->toDateString(), $ecriture->journal, Str::limit('Extourne de '.$ecriture->numero.' — '.$ecriture->libelle, 250), $ecriture->piece,
                $ecriture->lignes->map(fn ($l) => ['compte' => $l->compte, 'libelle' => $l->libelle, 'debit' => $l->credit, 'credit' => $l->debit])->all());
            $inverse->update(['extourne_id' => $ecriture->id]);
            $this->valider($inverse);

            return $inverse;
        });
    }

    // ══════════════════════════════════════════════════════════════
    // Les livres
    // ══════════════════════════════════════════════════════════════

    /** Lignes qui comptent : automatiques, et manuelles une fois validées. */
    private function lignesComptees()
    {
        return DB::table('lignes_ecriture AS l')->join('ecritures AS e', 'e.id', '=', 'l.ecriture_id')
            ->where(fn ($q) => $q->where('e.est_automatique', true)->orWhere('e.statut', 'validee'));
    }

    /**
     * La balance : pour chaque compte, ce qu'il portait, ce qui a bougé, ce
     * qu'il porte. Charges et produits repartent de zéro chaque année ; le
     * résultat des années passées rejoint le report à nouveau.
     *
     * @return Collection<int, object>
     */
    public function balance(string $du, string $au): Collection
    {
        $exercice = substr($du, 0, 4).'-01-01';
        $gestion = "LEFT(l.compte, 1) IN ('6', '7', '8')";

        $lignes = $this->lignesComptees()->where('e.date_ecriture', '<=', $au)
            ->whereRaw("(NOT {$gestion} OR e.date_ecriture >= ?)", [$exercice])
            ->groupBy('l.compte')
            ->selectRaw('l.compte')
            ->selectRaw('SUM(CASE WHEN e.date_ecriture < ? THEN l.debit - l.credit ELSE 0 END) AS ouverture', [$du])
            ->selectRaw('SUM(CASE WHEN e.date_ecriture >= ? THEN l.debit ELSE 0 END) AS debit', [$du])
            ->selectRaw('SUM(CASE WHEN e.date_ecriture >= ? THEN l.credit ELSE 0 END) AS credit', [$du])
            ->get()->keyBy('compte');

        $anterieur = (float) $this->lignesComptees()->where('e.date_ecriture', '<', $exercice)->whereRaw($gestion)
            ->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) AS t')->value('t');
        if (abs($anterieur) >= 0.01) {
            $report = $this->correspondances()['report'];
            $lignes[$report] ??= (object) ['compte' => $report, 'ouverture' => 0, 'debit' => 0, 'credit' => 0];
            $lignes[$report]->ouverture = (float) $lignes[$report]->ouverture + $anterieur;
        }

        $libelles = CompteComptable::pluck('libelle', 'numero');

        return $lignes->map(function ($l) use ($libelles) {
            $ouverture = round((float) $l->ouverture, 2);
            $cloture = round($ouverture + (float) $l->debit - (float) $l->credit, 2);

            return (object) [
                'compte' => (string) $l->compte, 'libelle' => $libelles[$l->compte] ?? '', 'classe' => (int) substr($l->compte, 0, 1),
                'ouverture' => $ouverture, 'debit' => round((float) $l->debit, 2), 'credit' => round((float) $l->credit, 2),
                'cloture' => $cloture, 'solde_debiteur' => max(0, $cloture), 'solde_crediteur' => max(0, -$cloture),
            ];
        })->sortBy('compte')->values();
    }

    /** Solde d'un compte à une date (positif : débiteur). */
    public function soldeCompte(string $compte, ?string $au = null, ?string $tiersId = null): float
    {
        return round((float) $this->lignesComptees()->where('l.compte', $compte)
            ->when($au, fn ($q) => $q->where('e.date_ecriture', '<=', $au))
            ->when($tiersId, fn ($q) => $q->where('l.tiers_id', $tiersId))
            ->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) AS t')->value('t'), 2);
    }

    /**
     * Le grand livre d'un compte : ses mouvements, avec leur solde courant.
     *
     * @return array{ouverture: float, mouvements: \Illuminate\Contracts\Pagination\LengthAwarePaginator}
     */
    public function grandLivre(string $compte, string $du, string $au, int $parPage = 100): array
    {
        $gestion = in_array($compte[0], ['6', '7', '8'], true);
        $ouverture = round((float) $this->lignesComptees()->where('l.compte', $compte)->where('e.date_ecriture', '<', $du)
            ->when($gestion, fn ($q) => $q->where('e.date_ecriture', '>=', substr($du, 0, 4).'-01-01'))
            ->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) AS t')->value('t'), 2);

        // Le solde courant se calcule en base : il reste juste d'une page à l'autre.
        $courant = $this->lignesComptees()->where('l.compte', $compte)->whereBetween('e.date_ecriture', [$du, $au])
            ->selectRaw('e.id AS ecriture_id, e.numero, e.journal, e.date_ecriture, e.piece, e.libelle AS entete, l.libelle, l.debit, l.credit, l.tiers_type, l.tiers_id, l.id')
            ->selectRaw('SUM(l.debit - l.credit) OVER (ORDER BY e.date_ecriture, e.numero, l.ordre, l.id) AS cumul');
        $mouvements = DB::query()->fromSub($courant, 'm')->orderBy('date_ecriture')->orderBy('numero')->orderBy('id')->paginate($parPage)->withQueryString();
        foreach ($mouvements as $m) {
            $m->solde = round($ouverture + (float) $m->cumul, 2);
        }

        return ['ouverture' => $ouverture, 'mouvements' => $mouvements];
    }

    /**
     * Compte de résultat et bilan simplifiés, tirés de la balance.
     *
     * @return array{charges: Collection, produits: Collection, total_charges: float, total_produits: float, resultat: float, actif: Collection, passif: Collection, total_actif: float, total_passif: float}
     */
    public function etats(string $du, string $au): array
    {
        $exercice = $this->balance($du, $au);
        $gestion = $exercice->whereIn('classe', [6, 7, 8])
            ->map(fn ($c) => (object) ['compte' => $c->compte, 'libelle' => $c->libelle, 'montant' => round($c->debit - $c->credit, 2)]);
        $estProduit = fn ($c) => $c->compte[0] === '7' || str_starts_with($c->compte, '82') || str_starts_with($c->compte, '84');
        $produits = $gestion->filter($estProduit)->map(fn ($c) => (object) [...(array) $c, 'montant' => -$c->montant])->filter(fn ($c) => abs($c->montant) >= 0.01)->values();
        $charges = $gestion->reject($estProduit)->filter(fn ($c) => abs($c->montant) >= 0.01)->values();

        // Au bilan, le résultat est celui de l'exercice, depuis janvier.
        $annee = $this->balance(substr($au, 0, 4).'-01-01', $au);
        $resultatExercice = round(-$annee->whereIn('classe', [6, 7, 8])->sum('cloture'), 2);
        $bilan = $annee->whereIn('classe', [1, 2, 3, 4, 5])->filter(fn ($c) => abs($c->cloture) >= 0.01);
        // Un amortissement diminue l'actif : il s'y lit en moins.
        $aLActif = fn ($c) => $c->classe === 2 || $c->classe === 3 || ($c->classe > 3 && $c->cloture > 0);
        $actif = $bilan->filter($aLActif)->map(fn ($c) => (object) ['compte' => $c->compte, 'libelle' => $c->libelle, 'montant' => $c->cloture])->values();
        $passif = $bilan->reject($aLActif)->map(fn ($c) => (object) ['compte' => $c->compte, 'libelle' => $c->libelle, 'montant' => -$c->cloture])->values()
            ->push((object) ['compte' => '1310', 'libelle' => 'Résultat de l\'exercice', 'montant' => $resultatExercice]);

        return [
            'charges' => $charges, 'produits' => $produits,
            'total_charges' => round($charges->sum('montant'), 2), 'total_produits' => round($produits->sum('montant'), 2),
            'resultat' => round($produits->sum('montant') - $charges->sum('montant'), 2),
            'actif' => $actif, 'passif' => $passif,
            'total_actif' => round($actif->sum('montant'), 2), 'total_passif' => round($passif->sum('montant'), 2),
        ];
    }

    /**
     * Les livres disent-ils la même chose que le terrain ? Chaque solde se
     * compare à ce que l'application sait par ailleurs.
     *
     * @return Collection<int, object{libelle: string, livres: float, terrain: float, ecart: float, explication: string}>
     */
    public function controles(): Collection
    {
        $c = $this->correspondances();
        $lignes = collect();
        $ajouter = fn (string $libelle, float $livres, float $terrain, string $explication) => $lignes->push((object) [
            'libelle' => $libelle, 'livres' => round($livres, 2), 'terrain' => round($terrain, 2),
            'ecart' => round($livres - $terrain, 2), 'explication' => $explication,
        ]);

        $t = $this->lignesComptees()->selectRaw('COALESCE(SUM(l.debit), 0) AS d, COALESCE(SUM(l.credit), 0) AS c')->first();
        $ajouter('Total des débits et des crédits', (float) $t->d, (float) $t->c, 'Une comptabilité en partie double est toujours équilibrée.');

        $finance = app(FinanceService::class);
        foreach (CompteTresorerie::orderBy('type')->get() as $compte) {
            $ajouter('Trésorerie — '.$compte->nom, $this->soldeCompte($c['tresorerie_'.$compte->type], null, $compte->id), $finance->solde($compte), 'Solde du compte dans la gestion financière.');
        }

        $synthese = app(CreanceService::class)->synthese()['lignes'];
        $ajouter('Patients — ticket modérateur', $this->soldeCompte($c['ticket_moderateur']), $synthese['ticket']['total'], 'Factures d\'assurés encore dues au guichet.');
        $ajouter('Patients payants', $this->soldeCompte($c['patient_payant']), $synthese['payant']['total'], 'Factures de patients payants encore dues.');
        $litige = (float) DB::table('rejets_convention AS r')->join('factures_convention AS f', 'f.id', '=', 'r.facture_convention_id')
            ->whereNotIn('r.statut', ['leve', 'abandonne'])->where('f.statut', '<>', 'annulee')->sum(DB::raw('r.montant * '.self::TAUX));
        $ajouter('Assurances et conventions', $this->soldeCompte($c['assurance']), $synthese['assurance']['total'] + $synthese['a_facturer']['total'] + $litige,
            'Bordereaux dus, parts pas encore facturées et rejets en discussion.');
        $ajouter('Acomptes des patients', -$this->soldeCompte($c['acompte_patient']),
            (float) DB::table('cautions')->sum(DB::raw('montant_cdf - montant_impute_cdf - montant_rembourse_cdf')), 'Acomptes et crédits encore à la disposition des patients.');
        $ajouter('Fournisseurs du dépôt', -$this->soldeCompte($c['fournisseur']), (float) $finance->dettesFournisseurs()->sum('reste_cdf'), 'Réceptions pas encore payées.');
        $ajouter('Salaires nets dus', -$this->soldeCompte($c['net_a_payer']),
            (float) DB::table('bulletins_paie AS b')->join('periodes_paie AS p', 'p.id', '=', 'b.periode_paie_id')->whereIn('p.statut', ['validee', 'payee'])->whereNull('b.paye_le')->where('b.net', '>', 0)->sum('b.net'),
            'Bulletins validés, pas encore payés.');

        return $lignes;
    }

    /** Une période se lit-elle encore comme provisoire ? */
    public function estProvisoire(string $au): bool
    {
        return ! ClotureFinanciere::estClos($au);
    }
}
