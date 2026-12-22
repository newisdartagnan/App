<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\BudgetRecette;
use App\Models\ClotureFinanciere;
use App\Models\CompteTresorerie;
use App\Models\Depense;
use App\Models\EngagementPaiement;
use App\Models\PeriodePaie;
use App\Models\ReceptionStock;
use App\Models\RubriqueDepense;
use App\Models\TransfertTresorerie;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Trésorerie, dépenses et budget.
 *
 * Les montants se comparent en francs congolais (équivalent CDF au taux du
 * jour de l'opération) : la caisse encaisse en CDF et en USD, la direction
 * lit un seul total.
 */
class FinanceService
{
    public function __construct(private readonly DeviseService $devises) {}

    public function numero(string $prefixe, string $table): string
    {
        $annee = now()->format('Y');
        $n = DB::table($table)->where('numero', 'like', "{$prefixe}-{$annee}-%")->count() + 1;
        do {
            $numero = sprintf('%s-%s-%05d', $prefixe, $annee, $n++);
        } while (DB::table($table)->where('numero', $numero)->exists());

        return $numero;
    }

    public function enregistrerDepense(array $donnees): Depense
    {
        $this->verifierPeriodeOuverte($donnees['date_depense']);
        $devise = $donnees['devise'] ?? 'CDF';
        $taux = $devise === 'CDF' ? 1.0 : $this->devises->taux($devise);

        // Une réception se règle dans sa devise, et pas plus qu'elle ne vaut.
        if (! empty($donnees['reception_id']) && $reception = ReceptionStock::find($donnees['reception_id'])) {
            $enCours = (float) Depense::where('reception_id', $reception->id)->whereIn('statut', ['en_attente', 'approuvee'])->sum('montant');
            $reste = $reception->resteAPayer() - $enCours;
            if ($devise !== $reception->devise) {
                throw new \RuntimeException("La réception {$reception->numero} est en {$reception->devise} : réglez-la dans cette devise.");
            }
            if ((float) $donnees['montant'] > $reste + 0.009) {
                throw new \RuntimeException("La réception {$reception->numero} ne doit plus que ".number_format(max(0, $reste), 2, ',', ' ')." {$devise}, règlements en cours compris.");
            }
        }

        return Depense::create([
            ...$donnees,
            'numero' => $this->numero('DEP', 'depenses'),
            'devise' => $devise,
            'taux_change' => $taux,
            'montant_cdf' => round($this->devises->versCdf((float) $donnees['montant'], $devise, $taux), 2),
            'statut' => 'en_attente',
            'saisie_par' => auth()->id(),
        ]);
    }

    /**
     * Au-delà du budget de la rubrique, l'approbation demande une raison :
     * on ne bloque pas l'hôpital, on garde trace de qui a dépassé et pourquoi.
     */
    public function approuver(Depense $depense, ?string $motifDepassement = null): void
    {
        if ($depense->statut !== 'en_attente') {
            throw new \RuntimeException('Seule une dépense en attente s\'approuve.');
        }
        if ($depense->saisie_par === auth()->id() && ! auth()->user()->hasRole('super_admin')) {
            throw new \RuntimeException('Celui qui saisit une dépense ne l\'approuve pas lui-même.');
        }
        $disponible = $this->disponible($depense->rubrique, $depense->date_depense->year);
        $depasse = $disponible !== null && (float) $depense->montant_cdf > $disponible + 0.009;
        if ($depasse && blank($motifDepassement)) {
            throw new \RuntimeException('Cette dépense dépasse le budget « '.$depense->rubrique->libelle.' » : il reste '
                .number_format(max(0, $disponible), 0, ',', ' ').' FC. Indiquez le motif du dépassement pour l\'approuver quand même.');
        }
        $depense->update([
            'statut' => 'approuvee', 'approuvee_par' => auth()->id(), 'approuvee_at' => now(),
            'motif_depassement' => $depasse ? $motifDepassement : null,
        ]);
    }

    public function rejeter(Depense $depense, string $motif): void
    {
        if (! in_array($depense->statut, ['en_attente', 'approuvee'], true)) {
            throw new \RuntimeException('Cette dépense ne peut plus être rejetée.');
        }
        if ($depense->origine !== null) {
            throw new \RuntimeException('Cette dépense vient de la paie : c\'est la paie, ou l\'avance, qu\'il faut annuler.');
        }
        // Déjà approuvée, elle est dans les livres du mois de l'approbation.
        if ($depense->approuvee_at) {
            $this->verifierPeriodeOuverte($depense->approuvee_at);
        }
        $depense->update(['statut' => 'rejetee', 'motif_rejet' => $motif, 'approuvee_par' => auth()->id(), 'approuvee_at' => now()]);
    }

    /** Paiement depuis un compte : le solde doit le permettre. */
    public function payer(Depense $depense, CompteTresorerie $compte, ?string $mode = null): void
    {
        if ($depense->statut !== 'approuvee') {
            throw new \RuntimeException('Une dépense se paie après approbation.');
        }
        $this->verifierPeriodeOuverte(now());
        if ($this->solde($compte) < (float) $depense->montant_cdf - 0.005) {
            throw new \RuntimeException('Solde insuffisant sur « '.$compte->nom.' ».');
        }

        DB::transaction(function () use ($depense, $compte, $mode) {
            $depense->update([
                'statut' => 'payee',
                'compte_tresorerie_id' => $compte->id,
                'mode_paiement' => $mode ?? $depense->mode_paiement,
                'payee_par' => auth()->id(),
                'payee_at' => now(),
            ]);
            if ($depense->reception_id) {
                $reception = ReceptionStock::lockForUpdate()->find($depense->reception_id);
                $reception?->update(['montant_paye' => (float) $reception->montant_paye + (float) $depense->montant]);
            }
            if ($depense->origine) {
                app(PaieService::class)->apresPaiement($depense);
            }
        });
    }

    public function transferer(CompteTresorerie $source, CompteTresorerie $destination, float $montantCdf, ?string $reference, ?string $observations, string $date): TransfertTresorerie
    {
        if ($source->id === $destination->id) {
            throw new \RuntimeException('Choisissez deux comptes différents.');
        }
        $this->verifierPeriodeOuverte($date);
        if ($this->solde($source) < $montantCdf - 0.005) {
            throw new \RuntimeException('Solde insuffisant sur « '.$source->nom.' ».');
        }

        return TransfertTresorerie::create([
            'numero' => $this->numero('TRF', 'transferts_tresorerie'),
            'date_transfert' => $date,
            'compte_source_id' => $source->id,
            'compte_destination_id' => $destination->id,
            'montant_cdf' => $montantCdf,
            'reference' => $reference,
            'observations' => $observations,
            'user_id' => auth()->id(),
        ]);
    }

    /**
     * Tout l'argent reçu, d'où qu'il vienne, en francs : guichet, acomptes,
     * règlements des assurances — moins les acomptes rendus.
     *
     * Les acomptes et les assurances n'entraient pas dans la trésorerie :
     * une hospitalisation réglée d'avance ou un virement d'assureur laissait
     * le solde de la banque inchangé. Un crédit né d'un avoir n'est pas de
     * l'argent reçu ; il n'en sort que lorsqu'on le rembourse.
     */
    public function recettes(?string $du = null, ?string $au = null): Builder
    {
        $borner = fn (Builder $q, string $colonne) => $q
            ->when($du, fn ($q) => $q->where($colonne, '>=', $du.' 00:00:00'))
            ->when($au, fn ($q) => $q->where($colonne, '<=', $au.' 23:59:59.999'));

        $flux = $borner(DB::table('paiements'), 'date_paiement')
            ->selectRaw("'guichet' AS nature, date_paiement AS date, mode_paiement AS mode, montant_cdf")
            ->unionAll($borner(DB::table('cautions')->where('type', '<>', 'avoir'), 'created_at')
                ->selectRaw("'acompte' AS nature, created_at AS date, mode_paiement AS mode, montant_cdf"))
            ->unionAll($borner(DB::table('reglements_convention AS r')->join('factures_convention AS fc', 'fc.id', '=', 'r.facture_convention_id'), 'r.date_reglement')
                ->selectRaw("'assurance' AS nature, r.date_reglement AS date, r.mode_paiement AS mode, ROUND(r.montant * COALESCE(NULLIF(fc.taux_change, 0), 1), 2) AS montant_cdf"))
            ->unionAll($borner(DB::table('cautions')->where('montant_rembourse_cdf', '>', 0)->whereNotNull('rembourse_le'), 'rembourse_le')
                ->selectRaw("'remboursement' AS nature, rembourse_le AS date, CASE WHEN mode_paiement = 'avoir' THEN 'especes' ELSE mode_paiement END AS mode, -montant_rembourse_cdf AS montant_cdf"));

        return DB::query()->fromSub($flux, 'flux');
    }

    public const NATURES_RECETTE = [
        'guichet' => 'Encaissements au guichet', 'acompte' => 'Acomptes des patients',
        'assurance' => 'Règlements des assurances', 'remboursement' => 'Acomptes rendus aux patients',
    ];

    /** Les recettes arrivées sur ce compte, selon leur mode de paiement. */
    public function recettesDuCompte(CompteTresorerie $compte, ?string $du = null, ?string $au = null): Builder
    {
        $modes = (array) ($compte->modes_paiement ?? []);

        return $this->recettes($du, $au)
            ->whereIn('mode', $modes === [] ? ['__aucun__'] : $modes)
            ->when($compte->date_solde_initial, fn ($q) => $q->where('date', '>=', $compte->date_solde_initial->startOfDay()));
    }

    public function solde(CompteTresorerie $compte, ?string $jusquau = null): float
    {
        $recettes = (float) $this->recettesDuCompte($compte, null, $jusquau)->sum('montant_cdf');
        $depenses = (float) Depense::where('compte_tresorerie_id', $compte->id)->where('statut', 'payee')
            ->when($jusquau, fn ($q) => $q->where('payee_at', '<=', $jusquau.' 23:59:59'))->sum('montant_cdf');
        $entrees = (float) TransfertTresorerie::where('compte_destination_id', $compte->id)
            ->when($jusquau, fn ($q) => $q->where('date_transfert', '<=', $jusquau))->sum('montant_cdf');
        $sorties = (float) TransfertTresorerie::where('compte_source_id', $compte->id)
            ->when($jusquau, fn ($q) => $q->where('date_transfert', '<=', $jusquau))->sum('montant_cdf');

        return round((float) $compte->solde_initial + $recettes + $entrees - $sorties - $depenses, 2);
    }

    /**
     * Journal de trésorerie d'un compte : recettes du jour (groupées),
     * dépenses payées et transferts, avec le solde courant.
     */
    public function journal(CompteTresorerie $compte, string $du, string $au): Collection
    {
        $soldeDepart = $this->solde($compte, Carbon::parse($du)->subDay()->toDateString());

        $recettes = $this->recettesDuCompte($compte, $du, $au)
            ->selectRaw('DATE(date) AS jour, nature, SUM(montant_cdf) AS total, COUNT(*) AS n')
            ->groupBy('jour', 'nature')->get()
            ->map(fn ($r) => (object) [
                'date' => $r->jour, 'libelle' => self::NATURES_RECETTE[$r->nature]." ({$r->n})", 'piece' => null,
                'entree' => max(0, (float) $r->total), 'sortie' => max(0, -(float) $r->total),
            ]);

        $depenses = Depense::with('rubrique')->where('compte_tresorerie_id', $compte->id)->where('statut', 'payee')
            ->whereBetween('payee_at', [$du.' 00:00:00', $au.' 23:59:59'])->get()
            ->map(fn ($d) => (object) ['date' => $d->payee_at->toDateString(), 'libelle' => $d->libelle.' — '.$d->rubrique?->libelle, 'piece' => $d->numero, 'entree' => 0.0, 'sortie' => (float) $d->montant_cdf]);

        $transferts = TransfertTresorerie::with(['source', 'destination'])
            ->where(fn ($q) => $q->where('compte_source_id', $compte->id)->orWhere('compte_destination_id', $compte->id))
            ->whereBetween('date_transfert', [$du, $au])->get()
            ->map(fn ($t) => (object) [
                'date' => $t->date_transfert->toDateString(),
                'libelle' => $t->compte_source_id === $compte->id ? 'Transfert vers '.$t->destination?->nom : 'Transfert reçu de '.$t->source?->nom,
                'piece' => $t->numero,
                'entree' => $t->compte_destination_id === $compte->id ? (float) $t->montant_cdf : 0.0,
                'sortie' => $t->compte_source_id === $compte->id ? (float) $t->montant_cdf : 0.0,
            ]);

        $solde = $soldeDepart;

        return collect([(object) ['date' => $du, 'libelle' => 'Solde au '.Carbon::parse($du)->format('d/m/Y'), 'piece' => null, 'entree' => 0.0, 'sortie' => 0.0, 'solde' => $soldeDepart]])
            ->concat($recettes->concat($depenses)->concat($transferts)->sortBy('date')->values()
                ->map(function ($l) use (&$solde) {
                    $solde += $l->entree - $l->sortie;
                    $l->solde = round($solde, 2);

                    return $l;
                }));
    }

    /** Compte de résultat simplifié sur une période. */
    public function resultat(string $du, string $au): array
    {
        $lues = $this->recettes($du, $au)->selectRaw('nature, mode, SUM(montant_cdf) AS total')->groupBy('nature', 'mode')->get();
        $recettes = (float) $lues->sum('total');
        $parMode = $lues->groupBy('mode')->map(fn ($g) => (float) $g->sum('total'));
        $parNature = $lues->groupBy('nature')->map(fn ($g) => (float) $g->sum('total'));
        $depenses = Depense::with('rubrique')->where('statut', 'payee')
            ->whereBetween('payee_at', [$du.' 00:00:00', $au.' 23:59:59'])->get();
        $parRubrique = $depenses->groupBy(fn ($d) => $d->rubrique?->libelle ?? '—')->map(fn ($g) => (float) $g->sum('montant_cdf'))->sortDesc();
        $totalDepenses = (float) $depenses->sum('montant_cdf');

        return [
            'recettes' => $recettes,
            'recettes_par_mode' => $parMode,
            'recettes_par_nature' => $parNature,
            'depenses' => $totalDepenses,
            'depenses_par_rubrique' => $parRubrique,
            'resultat' => round($recettes - $totalDepenses, 2),
        ];
    }

    /**
     * Budget annuel par rubrique : prévu, engagé (approuvé, pas encore payé),
     * réalisé (payé), et ce qu'il reste à dépenser.
     */
    public function budget(int $annee): Collection
    {
        $prevus = Budget::where('annee', $annee)->pluck('montant_prevu_cdf', 'rubrique_id');
        $realises = Depense::where('statut', 'payee')->whereBetween('payee_at', ["{$annee}-01-01 00:00:00", "{$annee}-12-31 23:59:59"])
            ->selectRaw('rubrique_id, SUM(montant_cdf) AS total')->groupBy('rubrique_id')->pluck('total', 'rubrique_id');
        $engages = Depense::where('statut', 'approuvee')->whereBetween('date_depense', ["{$annee}-01-01", "{$annee}-12-31"])
            ->selectRaw('rubrique_id, SUM(montant_cdf) AS total')->groupBy('rubrique_id')->pluck('total', 'rubrique_id');
        // À mi-année, la moitié du budget devrait être consommée : au-delà,
        // la rubrique va trop vite.
        $ecoule = match (true) {
            $annee < now()->year => 1.0,
            $annee > now()->year => 0.0,
            default => now()->dayOfYear / now()->daysInYear,
        };

        return RubriqueDepense::orderBy('code')->get()->map(function ($r) use ($prevus, $realises, $engages, $ecoule) {
            $prevu = (float) ($prevus[$r->id] ?? 0);
            $realise = (float) ($realises[$r->id] ?? 0);
            $engage = (float) ($engages[$r->id] ?? 0);
            $consomme = $realise + $engage;

            return (object) [
                'rubrique' => $r, 'prevu' => $prevu, 'realise' => $realise, 'engage' => $engage,
                'ecart' => round($prevu - $realise, 2), 'disponible' => round($prevu - $consomme, 2),
                'taux' => $prevu > 0 ? round($realise / $prevu * 100, 1) : null,
                'taux_consomme' => $prevu > 0 ? round($consomme / $prevu * 100, 1) : null,
                'etat' => match (true) {
                    $prevu <= 0 => $consomme > 0 ? 'non_budgete' : 'vide',
                    $consomme > $prevu + 0.009 => 'depasse',
                    $ecoule > 0 && $ecoule < 1 && $consomme / $prevu > $ecoule * 1.15 => 'trop_vite',
                    default => 'normal',
                },
            ];
        });
    }

    /**
     * Dépenses payées de l'année, rubrique par rubrique et mois par mois.
     *
     * @return Collection<string, array<int, float>> rubrique_id => [mois => montant]
     */
    public function depensesParMois(int $annee): Collection
    {
        return Depense::where('statut', 'payee')->whereBetween('payee_at', ["{$annee}-01-01 00:00:00", "{$annee}-12-31 23:59:59"])
            ->selectRaw('rubrique_id, EXTRACT(MONTH FROM payee_at)::int AS mois, SUM(montant_cdf) AS total')
            ->groupBy('rubrique_id', 'mois')->get()
            ->groupBy('rubrique_id')->map(fn ($g) => $g->pluck('total', 'mois')->map(fn ($t) => (float) $t)->all());
    }

    /** Dépenses payées de l'année par service : qui consomme quoi. */
    public function depensesParService(int $annee): Collection
    {
        return DB::table('depenses AS d')->leftJoin('services AS s', 's.id', '=', 'd.service_id')
            ->where('d.statut', 'payee')->whereBetween('d.payee_at', ["{$annee}-01-01 00:00:00", "{$annee}-12-31 23:59:59"])
            ->selectRaw("COALESCE(s.nom, 'Dépenses communes') AS service, COUNT(*) AS nombre, SUM(d.montant_cdf) AS total")
            ->groupBy('service')->orderByDesc('total')->get();
    }

    /**
     * Budget de recettes : ce qu'on attendait de chaque prestation, ce qui a
     * été produit.
     */
    public function budgetRecettes(int $annee): Collection
    {
        $prevus = BudgetRecette::where('annee', $annee)->pluck('montant_prevu_cdf', 'type');
        $produits = app(ProductionService::class)->par('acte', "{$annee}-01-01", "{$annee}-12-31")->keyBy('cle');

        return collect(ProductionService::ACTES)->map(function ($libelle, $type) use ($prevus, $produits) {
            $prevu = (float) ($prevus[$type] ?? 0);
            $produit = (float) ($produits->get($type)->net ?? 0);

            return (object) [
                'type' => $type, 'libelle' => $libelle, 'prevu' => $prevu, 'produit' => $produit,
                'ecart' => round($produit - $prevu, 2), 'taux' => $prevu > 0 ? round($produit / $prevu * 100, 1) : null,
            ];
        })->values();
    }

    /** Ce qui reste à dépenser sur la rubrique ; null si elle n'est pas budgétée. */
    public function disponible(RubriqueDepense $rubrique, int $annee): ?float
    {
        $prevu = Budget::where('annee', $annee)->where('rubrique_id', $rubrique->id)->value('montant_prevu_cdf');
        if (! $prevu || (float) $prevu <= 0) {
            return null;
        }
        $consomme = (float) Depense::where('rubrique_id', $rubrique->id)
            ->where(fn ($q) => $q
                ->where(fn ($p) => $p->where('statut', 'payee')->whereBetween('payee_at', ["{$annee}-01-01 00:00:00", "{$annee}-12-31 23:59:59"]))
                ->orWhere(fn ($p) => $p->where('statut', 'approuvee')->whereBetween('date_depense', ["{$annee}-01-01", "{$annee}-12-31"])))
            ->sum('montant_cdf');

        return round((float) $prevu - $consomme, 2);
    }

    /**
     * Dettes envers les fournisseurs du dépôt, avec leur échéance : le délai
     * convenu court depuis la réception.
     */
    public function dettesFournisseurs(): Collection
    {
        $engagees = Depense::whereIn('statut', ['en_attente', 'approuvee'])->whereNotNull('reception_id')
            ->selectRaw('reception_id, SUM(montant) AS total')->groupBy('reception_id')->pluck('total', 'reception_id');

        return ReceptionStock::with('fournisseur')->where('origine', 'achat')
            ->whereColumn('montant_paye', '<', 'montant_total')->orderBy('date_reception')->get()
            ->map(function (ReceptionStock $r) use ($engagees) {
                $echeance = $r->date_reception->copy()->addDays((int) ($r->fournisseur?->delai_paiement_jours ?? 30));
                $retard = (int) $echeance->diffInDays(today(), false);

                return (object) [
                    'reception' => $r, 'fournisseur' => $r->fournisseur, 'reste' => $r->resteAPayer(),
                    'reste_cdf' => round($r->resteAPayer() * (float) ($r->taux_change ?: 1), 2),
                    'echeance' => $echeance, 'retard' => $retard,
                    'tranche' => app(RecouvrementService::class)->tranche($retard),
                    // Une dépense est déjà saisie pour la payer.
                    'en_paiement' => (float) ($engagees[$r->id] ?? 0),
                ];
            });
    }

    /**
     * Trésorerie des mois à venir : ce qui devrait entrer, ce qui devra
     * sortir, et le solde que cela laisse.
     *
     * Rien n'y est deviné : le guichet suit sa moyenne des 90 derniers jours,
     * les assurances l'échéance de leurs bordereaux — moins la part qu'on
     * craint de perdre —, les patients leurs engagements signés ; en face, les dépenses
     * approuvées, les fournisseurs à échéance, la paie du dernier mois validé
     * et la moyenne des autres dépenses.
     */
    public function previsions(int $mois = 6): array
    {
        $depart = CompteTresorerie::where('est_actif', true)->get()->sum(fn ($c) => $this->solde($c));
        $ilYA90 = now()->subDays(90)->toDateString();
        $guichetJour = (float) $this->recettes($ilYA90, now()->toDateString())
            ->whereIn('nature', ['guichet', 'acompte', 'remboursement'])->sum('montant_cdf') / 90;

        $risque = app(CreanceService::class)->tauxProvision();
        $bordereaux = app(RecouvrementService::class)->bordereauxOuverts()
            ->map(fn ($b) => ['attendu' => $b['reste_cdf'] * (1 - $risque[$b['tranche']] / 100)] + $b);
        $engagements = app(CreanceService::class)->suivre(EngagementPaiement::where('statut', 'en_cours')->get());
        $fournisseurs = $this->dettesFournisseurs();
        $approuvees = Depense::where('statut', 'approuvee')->whereNull('reception_id')->get(['date_depense', 'montant_cdf', 'origine']);
        $courantJour = (float) Depense::where('statut', 'payee')->whereNull('origine')->whereNull('reception_id')
            ->where('payee_at', '>=', $ilYA90.' 00:00:00')->sum('montant_cdf') / 90;
        $paie = PeriodePaie::whereIn('statut', ['validee', 'payee'])->orderByDesc('mois')->first();
        $paieMois = $paie ? (float) $paie->total_brut + (float) $paie->total_charges_patronales : 0.0;

        $solde = $depart;
        $lignes = [];
        for ($i = 0; $i < $mois; $i++) {
            $debut = $i === 0 ? today() : now()->startOfMonth()->addMonths($i);
            $fin = now()->startOfMonth()->addMonths($i)->endOfMonth();
            $jours = max(0, (int) $debut->copy()->startOfDay()->diffInDays($fin->copy()->startOfDay()) + ($i === 0 ? 0 : 1));
            // Ce qui est déjà échu est attendu tout de suite.
            $dedans = fn ($date) => $i === 0 ? $date->lte($fin) : $date->betweenIncluded($debut, $fin);

            $entrees = [
                'guichet' => round($guichetJour * $jours, 2),
                'assurances' => round((float) $bordereaux->filter(fn ($b) => $dedans($b['echeance']))->sum('attendu'), 2),
                'engagements' => round((float) $engagements->flatMap(fn ($e) => $e->suivi)->filter(fn ($s) => $s->manque > 0 && $dedans($s->date))->sum('manque'), 2),
            ];
            // La paie d'un mois sort une fois ; celle déjà validée est dans
            // les dépenses approuvées.
            $moisCle = $fin->format('Y-m');
            $dejaValidee = $paie && $paie->mois >= $moisCle;
            $sorties = [
                'approuvees' => $i === 0 ? round((float) $approuvees->sum('montant_cdf'), 2) : 0.0,
                'fournisseurs' => round((float) $fournisseurs->filter(fn ($f) => $dedans($f->echeance))->sum('reste_cdf'), 2),
                'paie' => $dejaValidee ? 0.0 : round($paieMois, 2),
                'courantes' => round($courantJour * $jours, 2),
            ];
            $solde = round($solde + array_sum($entrees) - array_sum($sorties), 2);
            $lignes[] = (object) [
                'mois' => $fin->copy()->locale('fr')->translatedFormat('F Y'), 'entrees' => $entrees, 'sorties' => $sorties,
                'total_entrees' => array_sum($entrees), 'total_sorties' => array_sum($sorties), 'solde' => $solde,
            ];
        }

        return ['depart' => round($depart, 2), 'lignes' => collect($lignes), 'guichet_jour' => $guichetJour, 'courant_jour' => $courantJour, 'paie' => $paie];
    }

    public function cloturer(string $mois, ?string $observations = null): ClotureFinanciere
    {
        if (ClotureFinanciere::where('mois', $mois)->exists()) {
            throw new \RuntimeException("Le mois {$mois} est déjà clôturé.");
        }
        $debut = Carbon::createFromFormat('Y-m-d', $mois.'-01')->startOfMonth();
        if ($debut->copy()->endOfMonth()->isFuture()) {
            throw new \RuntimeException('On ne clôture qu\'un mois terminé.');
        }
        if (Depense::whereIn('statut', ['en_attente', 'approuvee'])->whereBetween('date_depense', [$debut, $debut->copy()->endOfMonth()])->exists()) {
            throw new \RuntimeException('Des dépenses de ce mois attendent encore approbation ou paiement.');
        }
        $resultat = $this->resultat($debut->toDateString(), $debut->copy()->endOfMonth()->toDateString());

        return DB::transaction(function () use ($mois, $debut, $resultat, $observations) {
            // Les livres du mois se figent avec lui.
            app(ComptabiliteService::class)->figer($debut);

            return ClotureFinanciere::create([
                'mois' => $mois,
                'total_recettes_cdf' => $resultat['recettes'],
                'total_depenses_cdf' => $resultat['depenses'],
                'observations' => $observations,
                'user_id' => auth()->id(),
            ]);
        });
    }

    public function verifierPeriodeOuverte(\DateTimeInterface|string $date): void
    {
        if (ClotureFinanciere::estClos($date)) {
            throw new \RuntimeException('Cette période est clôturée : aucune opération ne peut plus y être enregistrée.');
        }
    }
}
