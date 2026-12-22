<?php

namespace App\Services;

use App\Models\AbsenceAgent;
use App\Models\Agent;
use App\Models\AvanceSalaire;
use App\Models\BaremeCategorie;
use App\Models\BulletinPaie;
use App\Models\Depense;
use App\Models\ElementAgent;
use App\Models\PeriodePaie;
use App\Models\RetenueAvance;
use App\Models\RubriqueDepense;
use App\Models\VariablePaie;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * La paie du mois.
 *
 * Préparer : un bulletin par agent en service, calculé sur sa catégorie, ses
 * primes, ses absences et ses avances. Tant que rien n'est validé, tout se
 * recalcule. Valider : un autre que celui qui a préparé ; les bulletins se
 * figent et la trésorerie reçoit de quoi payer — une dépense par catégorie
 * et mode de paiement, plus la CNSS, l'IPR, l'INPP et l'ONEM.
 *
 * Les taux légaux ne sont pas dans le code : ils se règlent à l'écran, et
 * aucune paie ne se valide avant qu'un responsable les ait confirmés.
 */
class PaieService
{
    /**
     * Valeurs de départ, à confirmer auprès de la CNSS, de la DGI, de l'INPP
     * et de l'ONEM. Tranches de l'IPR annuelles, en francs.
     */
    public const PARAMETRES = [
        'cnss_agent' => 5.0,
        'cnss_patronale' => 13.0,
        'inpp' => 3.0,
        'onem' => 0.2,
        'ipr_tranches' => [
            ['jusqua' => 1944000, 'taux' => 3], ['jusqua' => 21600000, 'taux' => 15],
            ['jusqua' => 43200000, 'taux' => 30], ['jusqua' => null, 'taux' => 40],
        ],
        'ipr_plafond' => 30.0,
        'ipr_minimum' => 2000.0,
        'ipr_reduction' => 2.0,
        'ipr_max_personnes' => 9,
    ];

    public function __construct(
        private readonly ParametreService $parametres,
        private readonly DeviseService $devises,
        private readonly FinanceService $finance,
    ) {}

    // ══════════════════════════════════════════════════════════════
    // Réglages
    // ══════════════════════════════════════════════════════════════

    /** @return array<string, mixed> */
    public function reglages(): array
    {
        return array_merge(self::PARAMETRES, (array) $this->parametres->lire('paie_taux', []));
    }

    /** @return array{par: ?string, le: ?string}|null qui a confirmé les taux, et quand */
    public function confirmation(): ?array
    {
        return $this->parametres->lire('paie_confirmation') ?: null;
    }

    public function regler(array $taux, bool $confirmer): void
    {
        $avant = $this->reglages();
        $this->parametres->ecrire('paie_taux', $taux);

        if ($confirmer) {
            $this->parametres->ecrire('paie_confirmation', ['par' => auth()->user()?->nom_complet, 'le' => now()->toDateTimeString()]);
        } elseif ($avant != $this->reglages()) {
            // Des taux changés sont des taux à confirmer de nouveau.
            $this->parametres->ecrire('paie_confirmation', []);
        }
    }

    // ══════════════════════════════════════════════════════════════
    // Calculs
    // ══════════════════════════════════════════════════════════════

    /** IPR mensuel : barème annuel, plafond, réduction pour personnes à charge. */
    public function ipr(float $imposable, int $personnes, array $p): float
    {
        if ($imposable <= 0) {
            return 0.0;
        }

        $annuel = $imposable * 12;
        $impot = 0.0;
        $bas = 0.0;
        foreach ($p['ipr_tranches'] as $tranche) {
            $haut = $tranche['jusqua'] === null ? INF : (float) $tranche['jusqua'];
            if ($annuel > $bas) {
                $impot += (min($annuel, $haut) - $bas) * (float) $tranche['taux'] / 100;
            }
            $bas = $haut;
        }

        $mensuel = min($impot, $annuel * (float) $p['ipr_plafond'] / 100) / 12;
        $mensuel *= 1 - min($personnes, (int) $p['ipr_max_personnes']) * (float) $p['ipr_reduction'] / 100;

        return round(max($mensuel, (float) $p['ipr_minimum']));
    }

    /** Jours ouvrables, du lundi au samedi, bornes comprises. */
    public static function joursOuvrables(Carbon $du, Carbon $au): int
    {
        $n = 0;
        for ($j = $du->copy()->startOfDay(); $j->lte($au); $j->addDay()) {
            $n += $j->isSunday() ? 0 : 1;
        }

        return $n;
    }

    /**
     * Jours du mois que l'agent n'a pas à être payé : avant son embauche,
     * après sa sortie, absences sans solde. Un jour ne compte qu'une fois.
     *
     * @param  Collection<int, AbsenceAgent>  $absences
     */
    private function joursNonPayes(Agent $agent, Carbon $debut, Carbon $fin, Collection $absences): int
    {
        $n = 0;
        for ($j = $debut->copy(); $j->lte($fin); $j->addDay()) {
            if ($j->isSunday()) {
                continue;
            }
            $dehors = ($agent->date_embauche && $j->lt($agent->date_embauche)) || ($agent->date_sortie && $j->gt($agent->date_sortie));
            if ($dehors || $absences->contains(fn ($a) => $j->betweenIncluded($a->du, $a->au))) {
                $n++;
            }
        }

        return $n;
    }

    // ══════════════════════════════════════════════════════════════
    // Préparation
    // ══════════════════════════════════════════════════════════════

    public function preparer(string $mois): PeriodePaie
    {
        if (PeriodePaie::where('mois', $mois)->exists()) {
            throw new \RuntimeException('La paie de ce mois est déjà préparée.');
        }

        return DB::transaction(function () use ($mois) {
            $periode = PeriodePaie::create([
                'mois' => $mois, 'statut' => 'brouillon', 'parametres' => $this->reglages(), 'preparee_par' => auth()->id(),
            ]);
            $this->calculer($periode);

            return $periode->fresh();
        });
    }

    /** Refait tous les bulletins d'une paie en préparation. */
    public function recalculer(PeriodePaie $periode): void
    {
        $this->exigerModifiable($periode);
        DB::transaction(function () use ($periode) {
            // Celui qui recalcule a préparé : il ne validera pas sa paie.
            $periode->update(['parametres' => $this->reglages(), 'preparee_par' => auth()->id()]);
            $this->calculer($periode);
        });
    }

    /** @return Collection<int, Agent> agents à payer ce mois-là */
    private function agentsAPayer(Carbon $debut, Carbon $fin): Collection
    {
        return Agent::with(['categorie'])
            ->where(fn ($q) => $q->where('statut', 'actif')->orWhere(fn ($s) => $s->where('statut', 'sorti')->where('date_sortie', '>=', $debut->toDateString())))
            ->where(fn ($q) => $q->whereNull('date_embauche')->orWhere('date_embauche', '<=', $fin->toDateString()))
            ->orderBy('nom')->orderBy('prenom')->get();
    }

    private function calculer(PeriodePaie $periode): void
    {
        $debut = $periode->debut();
        $fin = $periode->fin();
        $p = $periode->parametres;
        $periode->bulletins()->delete();

        $agents = $this->agentsAPayer($debut, $fin);
        $ids = $agents->pluck('id');

        // Tout est lu d'un coup : trois cents agents, pas trois cents requêtes.
        $baremes = BaremeCategorie::with('rubrique')->get()->groupBy('categorie_agent_id');
        $elements = ElementAgent::with('rubrique')->whereIn('agent_id', $ids)
            ->where(fn ($q) => $q->whereNull('du')->orWhere('du', '<=', $fin->toDateString()))
            ->where(fn ($q) => $q->whereNull('au')->orWhere('au', '>=', $debut->toDateString()))
            ->get()->groupBy('agent_id');
        $variables = VariablePaie::with('rubrique')->where('mois', $periode->mois)->whereIn('agent_id', $ids)->get()->groupBy('agent_id');
        $absences = AbsenceAgent::whereIn('agent_id', $ids)->where('statut', 'approuvee')->whereIn('type', AbsenceAgent::NON_PAYEES)
            ->where('du', '<=', $fin->toDateString())->where('au', '>=', $debut->toDateString())->get()->groupBy('agent_id');
        $avances = AvanceSalaire::whereIn('agent_id', $ids)->where('statut', 'versee')->where('premiere_retenue', '<=', $periode->mois)
            ->orderBy('date_demande')->get()->groupBy('agent_id');

        $ouvrables = self::joursOuvrables($debut, $fin);
        $taux = [];
        $rang = 0;
        $lignesTout = [];

        foreach ($agents as $agent) {
            $cdf = function (float $montant, ?string $devise) use (&$taux) {
                $devise = $devise ?: 'CDF';
                $taux[$devise] ??= $devise === 'CDF' ? 1.0 : $this->devises->taux($devise);

                return $montant * $taux[$devise];
            };

            $calcul = $this->calculerAgent(
                $agent, $p, $ouvrables,
                $ouvrables - $this->joursNonPayes($agent, $debut, $fin, $absences->get($agent->id, collect())),
                $baremes->get($agent->categorie_agent_id, collect()),
                $elements->get($agent->id, collect()),
                $variables->get($agent->id, collect()),
                $avances->get($agent->id, collect()),
                $cdf,
            );

            $bulletin = BulletinPaie::create([
                ...$calcul['bulletin'],
                'numero' => sprintf('BUL-%s-%04d', $periode->mois, ++$rang),
                'periode_paie_id' => $periode->id, 'agent_id' => $agent->id,
                'categorie_agent_id' => $agent->categorie_agent_id, 'categorie_libelle' => $agent->categorie?->libelle,
                'service_id' => $agent->service_id, 'fonction' => $agent->fonction,
                'mode_paiement' => $agent->mode_paiement, 'coordonnees_paiement' => $agent->coordonneesPaiement(),
            ]);

            foreach ($calcul['lignes'] as $i => $ligne) {
                $lignesTout[] = ['id' => (string) Str::uuid(), 'bulletin_paie_id' => $bulletin->id, 'ordre' => $i + 1] + $ligne;
            }
            foreach ($calcul['avances'] as $avanceId => $montant) {
                RetenueAvance::create(['avance_salaire_id' => $avanceId, 'bulletin_paie_id' => $bulletin->id, 'montant' => $montant]);
            }
        }

        foreach (array_chunk($lignesTout, 500) as $lot) {
            DB::table('lignes_bulletin')->insert($lot);
        }

        $periode->update([
            'parametres' => [...$p, 'taux_change' => $taux],
            'effectif' => $agents->count(),
            ...$this->totaux($periode),
        ]);
    }

    /** Le bulletin d'un agent, sans rien enregistrer. */
    private function calculerAgent(Agent $agent, array $p, int $ouvrables, int $payes, Collection $bareme, Collection $elements, Collection $variables, Collection $avances, \Closure $cdf): array
    {
        $prorata = $ouvrables > 0 ? $payes / $ouvrables : 0;

        // Le salaire de sa catégorie, sauf s'il en a un à lui. L'État paie
        // déjà ses agents, et un stagiaire n'a que ce qu'on lui a promis.
        $base = match (true) {
            $agent->salaire_base !== null => $cdf((float) $agent->salaire_base, $agent->devise_salaire),
            in_array($agent->regime, ['etat', 'stagiaire'], true) => 0.0,
            default => $cdf((float) ($agent->categorie?->salaire_base ?? 0), $agent->categorie?->devise),
        };
        $basePayee = round($base * $prorata);

        $lignes = [];
        if ($basePayee > 0) {
            $lignes[] = $this->ligne(null, 'BASE', 'Salaire de base'.($payes < $ouvrables ? " ({$payes}/{$ouvrables} jours)" : ''), 'gain', round($base), round($prorata * 100, 2), $basePayee);
        }

        $brut = $basePayee;
        $cotisable = $basePayee;
        $imposable = $basePayee;
        $autres = 0.0;

        // L'élément propre à l'agent remplace celui de sa catégorie.
        $propres = $elements->pluck('rubrique_paie_id');
        $sources = $bareme->whereNotIn('rubrique_paie_id', $propres)->concat($elements)
            ->filter(fn ($e) => $e->rubrique && $e->rubrique->est_actif && $e->rubrique->mode !== 'unite')
            ->map(fn ($e) => [$e->rubrique, (float) $e->valeur, $e->devise, 1.0, null]);

        // Gardes et heures : la quantité du mois, au prix saisi, sinon à
        // celui de l'agent, sinon à celui de sa catégorie.
        foreach ($variables as $v) {
            if (! $v->rubrique) {
                continue;
            }
            $prix = $v->valeur !== null
                ? [(float) $v->valeur, $v->devise]
                : (($e = $elements->firstWhere('rubrique_paie_id', $v->rubrique_paie_id) ?? $bareme->firstWhere('rubrique_paie_id', $v->rubrique_paie_id))
                    ? [(float) $e->valeur, $e->devise] : [0.0, 'CDF']);
            $sources->push([$v->rubrique, $prix[0], $prix[1], (float) $v->quantite, $v->motif]);
        }

        foreach ($sources->sortBy(fn ($s) => $s[0]->ordre)->values() as [$rubrique, $valeur, $devise, $quantite, $motif]) {
            [$assiette, $tauxLigne, $montant] = match ($rubrique->mode) {
                'pourcentage' => [round($base), $valeur, $base * $valeur / 100 * $quantite],
                'unite' => [$cdf($valeur, $devise), $quantite, $cdf($valeur, $devise) * $quantite],
                'par_enfant' => [$cdf($valeur, $devise), (float) $agent->enfants_a_charge, $cdf($valeur, $devise) * $agent->enfants_a_charge * $quantite],
                default => [null, null, $cdf($valeur, $devise) * $quantite],
            };
            $montant = round($montant * ($rubrique->sens === 'gain' && $rubrique->proratisee ? $prorata : 1));
            if ($montant <= 0) {
                continue;
            }
            $lignes[] = $this->ligne($rubrique->id, $rubrique->code, $rubrique->libelle.($motif ? " — {$motif}" : ''), $rubrique->sens, $assiette, $tauxLigne, $montant);
            if ($rubrique->sens === 'retenue') {
                $autres += $montant;

                continue;
            }
            $brut += $montant;
            $cotisable += $rubrique->cotisable ? $montant : 0;
            $imposable += $rubrique->imposable ? $montant : 0;
        }

        $cnss = $agent->soumis_cnss ? round($cotisable * (float) $p['cnss_agent'] / 100) : 0.0;
        $baseImposable = max(0, $imposable - $cnss);
        $ipr = $agent->soumis_ipr ? $this->ipr($baseImposable, (int) $agent->personnes_a_charge, $p) : 0.0;
        $cnssPatronale = $agent->soumis_cnss ? round($cotisable * (float) $p['cnss_patronale'] / 100) : 0.0;
        $inpp = $agent->soumis_cnss ? round($cotisable * (float) $p['inpp'] / 100) : 0.0;
        $onem = $agent->soumis_cnss ? round($cotisable * (float) $p['onem'] / 100) : 0.0;

        if ($cnss > 0) {
            $lignes[] = $this->ligne(null, 'CNSS', 'CNSS — part de l\'agent', 'retenue', $cotisable, $p['cnss_agent'], $cnss);
        }
        if ($ipr > 0) {
            $lignes[] = $this->ligne(null, 'IPR', 'Impôt professionnel sur les rémunérations', 'retenue', $baseImposable, null, $ipr);
        }

        // L'avance se reprend sur ce qui reste, jamais au-delà.
        $disponible = $brut - $cnss - $ipr - $autres;
        $reprises = [];
        foreach ($avances as $avance) {
            $montant = min($avance->mensualite(), $avance->reste(), max(0, $disponible));
            if ($montant <= 0) {
                continue;
            }
            $reprises[$avance->id] = $montant;
            $disponible -= $montant;
            $lignes[] = $this->ligne(null, 'AVANCE', 'Remboursement de l\'avance '.$avance->numero, 'retenue', $avance->reste(), null, $montant);
        }

        foreach ([['CNSSP', 'CNSS — part de l\'hôpital', $cnssPatronale, 'cnss_patronale'], ['INPP', 'INPP', $inpp, 'inpp'], ['ONEM', 'ONEM', $onem, 'onem']] as [$code, $libelle, $montant, $cle]) {
            if ($montant > 0) {
                $lignes[] = $this->ligne(null, $code, $libelle, 'patronale', $cotisable, $p[$cle], $montant);
            }
        }

        $net = $disponible;

        return [
            'bulletin' => [
                'jours_ouvrables' => $ouvrables, 'jours_payes' => $payes, 'salaire_base' => round($base), 'brut' => $brut,
                'base_cnss' => $agent->soumis_cnss ? $cotisable : 0, 'base_imposable' => $agent->soumis_ipr ? $baseImposable : 0,
                'cnss_agent' => $cnss, 'ipr' => $ipr, 'avances' => array_sum($reprises), 'autres_retenues' => $autres, 'net' => $net,
                'cnss_patronale' => $cnssPatronale, 'inpp' => $inpp, 'onem' => $onem,
                'anomalie' => $this->anomalie($agent, $brut, $net),
            ],
            'lignes' => $lignes,
            'avances' => $reprises,
        ];
    }

    private function anomalie(Agent $agent, float $brut, float $net): ?string
    {
        return match (true) {
            $net < 0 => 'Les retenues dépassent le salaire.',
            ! $agent->categorie_agent_id => 'Agent sans catégorie.',
            $brut <= 0 => 'Rien à payer : salaire ou barème manquant.',
            $agent->mode_paiement !== 'especes' && ! $agent->coordonneesPaiement() => 'Compte ou numéro de paiement manquant.',
            $agent->soumis_cnss && ! $agent->numero_cnss => 'Numéro CNSS manquant.',
            default => null,
        };
    }

    private function ligne(?string $rubriqueId, string $code, string $libelle, string $sens, ?float $base, float|int|string|null $taux, float $montant): array
    {
        return ['rubrique_paie_id' => $rubriqueId, 'code' => $code, 'libelle' => Str::limit($libelle, 195), 'sens' => $sens, 'base' => $base, 'taux' => $taux, 'montant' => $montant];
    }

    private function totaux(PeriodePaie $periode): array
    {
        $t = $periode->bulletins()->selectRaw('COALESCE(SUM(brut), 0) AS brut, COALESCE(SUM(cnss_agent + ipr + avances + autres_retenues), 0) AS retenues,
            COALESCE(SUM(net), 0) AS net, COALESCE(SUM(cnss_patronale + inpp + onem), 0) AS charges')->toBase()->first();

        return ['total_brut' => $t->brut, 'total_retenues' => $t->retenues, 'total_net' => $t->net, 'total_charges_patronales' => $t->charges];
    }

    // ══════════════════════════════════════════════════════════════
    // Validation et paiement
    // ══════════════════════════════════════════════════════════════

    public function valider(PeriodePaie $periode): void
    {
        $this->exigerModifiable($periode);
        if (! $this->confirmation()) {
            throw new \RuntimeException('Les taux de la CNSS, de l\'IPR, de l\'INPP et de l\'ONEM n\'ont pas été confirmés. Vérifiez-les dans les réglages de la paie, puis recalculez.');
        }
        if ($periode->preparee_par === auth()->id() && ! auth()->user()->hasRole('super_admin')) {
            throw new \RuntimeException('Celui qui prépare la paie ne la valide pas lui-même.');
        }
        $sansTaux = collect($periode->parametres)->except('taux_change')->all();
        if ($sansTaux != $this->reglages()) {
            throw new \RuntimeException('Les taux ont changé depuis le calcul : recalculez la paie avant de la valider.');
        }
        if ($n = $periode->bulletins()->where('net', '<', 0)->count()) {
            throw new \RuntimeException("{$n} bulletin(s) ont des retenues supérieures au salaire : corrigez-les d'abord.");
        }
        if (! $periode->bulletins()->where('net', '>', 0)->exists()) {
            throw new \RuntimeException('Il n\'y a rien à payer : complétez le barème des catégories.');
        }
        $this->finance->verifierPeriodeOuverte(now());

        DB::transaction(function () use ($periode) {
            foreach (RetenueAvance::with('avance')->whereIn('bulletin_paie_id', $periode->bulletins()->select('id'))->get() as $r) {
                $avance = AvanceSalaire::lockForUpdate()->find($r->avance_salaire_id);
                $rembourse = round((float) $avance->rembourse + (float) $r->montant, 2);
                $avance->update(['rembourse' => $rembourse, 'statut' => $rembourse >= (float) $avance->montant - 0.009 ? 'soldee' : 'versee']);
            }

            $periode->update(['statut' => 'validee', 'validee_par' => auth()->id(), 'validee_at' => now()]);
            $this->ouvrirPaiements($periode);
        });
    }

    /** Ce que la trésorerie devra sortir pour cette paie. */
    private function ouvrirPaiements(PeriodePaie $periode): void
    {
        $mois = $periode->libelleMois();
        $modes = Agent::MODES_PAIEMENT;

        $groupes = $periode->bulletins()->where('net', '>', 0)->toBase()
            ->selectRaw('categorie_agent_id, categorie_libelle, mode_paiement, COUNT(*) AS n, SUM(net) AS net')
            ->groupBy('categorie_agent_id', 'categorie_libelle', 'mode_paiement')
            ->orderBy('categorie_libelle')->orderBy('mode_paiement')->get();

        foreach ($groupes as $g) {
            $depense = $this->depense($periode, 'paie', 'SAL', (float) $g->net,
                "Paie de {$mois} — ".($g->categorie_libelle ?? 'Sans catégorie').' ('.mb_strtolower($modes[$g->mode_paiement] ?? $g->mode_paiement).", {$g->n} agent".($g->n > 1 ? 's' : '').')',
                'Personnel', $g->mode_paiement, $g->categorie_agent_id);
            $periode->bulletins()->where('net', '>', 0)->where('mode_paiement', $g->mode_paiement)
                ->where(fn ($q) => $g->categorie_agent_id ? $q->where('categorie_agent_id', $g->categorie_agent_id) : $q->whereNull('categorie_agent_id'))
                ->update(['depense_id' => $depense->id]);
        }

        $c = $periode->bulletins()->toBase()->selectRaw('SUM(cnss_agent + cnss_patronale) AS cnss, SUM(ipr) AS ipr, SUM(inpp) AS inpp, SUM(onem) AS onem')->first();
        foreach ([['cnss', 'CNSS', 'CNSS'], ['ipr', 'IPR', 'DGI'], ['inpp', 'INPP', 'INPP'], ['onem', 'ONEM', 'ONEM']] as [$origine, $nom, $beneficiaire]) {
            if ((float) $c->{$origine} > 0) {
                $this->depense($periode, $origine, 'CHS', (float) $c->{$origine}, "{$nom} de {$mois}", $beneficiaire);
            }
        }

        foreach ($this->retenuesAReverser($periode) as $r) {
            $this->depense($periode, 'retenue', 'SAL', (float) $r->total, "{$r->libelle} de {$mois} — à reverser", $r->libelle);
        }
    }

    public function retenuesAReverser(PeriodePaie $periode): Collection
    {
        return DB::table('lignes_bulletin AS l')->join('bulletins_paie AS b', 'b.id', '=', 'l.bulletin_paie_id')
            ->join('rubriques_paie AS r', 'r.id', '=', 'l.rubrique_paie_id')
            ->where('b.periode_paie_id', $periode->id)->where('l.sens', 'retenue')->where('r.a_reverser', true)
            ->groupBy('r.id', 'r.libelle')->selectRaw('r.libelle, SUM(l.montant) AS total')->orderBy('r.libelle')->get();
    }

    private function depense(PeriodePaie $periode, string $origine, string $rubrique, float $montant, string $libelle, string $beneficiaire, ?string $mode = null, ?string $categorieId = null): Depense
    {
        return Depense::create([
            'numero' => $this->finance->numero('DEP', 'depenses'),
            'date_depense' => today(),
            'rubrique_id' => $this->rubriqueDepense($rubrique),
            'libelle' => Str::limit($libelle, 250), 'beneficiaire' => $beneficiaire,
            'montant' => $montant, 'devise' => 'CDF', 'taux_change' => 1, 'montant_cdf' => $montant,
            'mode_paiement' => $mode, 'reference_piece' => 'PAIE-'.$periode->mois,
            // La validation de la paie vaut approbation.
            'statut' => 'approuvee', 'saisie_par' => $periode->preparee_par, 'approuvee_par' => auth()->id(), 'approuvee_at' => now(),
            'origine' => $origine, 'periode_paie_id' => $periode->id, 'categorie_agent_id' => $categorieId,
        ]);
    }

    private function rubriqueDepense(string $code): string
    {
        return RubriqueDepense::where('code', $code)->value('id')
            ?? RubriqueDepense::where('nature', 'personnel')->orderBy('code')->value('id')
            ?? RubriqueDepense::create(['code' => $code, 'libelle' => 'Charges de personnel', 'nature' => 'personnel', 'est_actif' => true, 'compte_comptable' => '6611'])->id;
    }

    /** La trésorerie a payé : les agents le sont. Appelé par FinanceService. */
    public function apresPaiement(Depense $depense): void
    {
        if ($depense->origine === 'avance') {
            AvanceSalaire::where('depense_id', $depense->id)->update(['statut' => 'versee']);

            return;
        }
        if ($depense->origine === 'paie') {
            BulletinPaie::where('depense_id', $depense->id)->update(['paye_le' => now()]);
        }
        $periode = $depense->periodePaie;
        if ($periode && ! $periode->depenses()->where('origine', 'paie')->where('statut', '<>', 'rejetee')->where('statut', '<>', 'payee')->exists()) {
            $periode->update(['statut' => 'payee']);
        }
    }

    /** Rouvre une paie validée par erreur, tant que rien n'en a été payé. */
    public function annulerValidation(PeriodePaie $periode, string $motif): void
    {
        if ($periode->statut !== 'validee') {
            throw new \RuntimeException('Seule une paie validée et pas encore payée se rouvre.');
        }
        if ($periode->depenses()->where('statut', 'payee')->exists()) {
            throw new \RuntimeException('Une partie de cette paie est déjà payée : elle ne se rouvre plus.');
        }
        $this->finance->verifierPeriodeOuverte($periode->validee_at);

        DB::transaction(function () use ($periode, $motif) {
            $periode->bulletins()->update(['depense_id' => null]);
            // Les dépenses restent au registre, rejetées, avec leur motif.
            $periode->depenses()->where('statut', 'approuvee')->update([
                'statut' => 'rejetee', 'motif_rejet' => 'Paie rouverte : '.$motif, 'updated_at' => now(),
            ]);
            foreach (RetenueAvance::whereIn('bulletin_paie_id', $periode->bulletins()->select('id'))->get() as $r) {
                $avance = AvanceSalaire::lockForUpdate()->find($r->avance_salaire_id);
                $avance->update(['rembourse' => max(0, round((float) $avance->rembourse - (float) $r->montant, 2)), 'statut' => 'versee']);
            }
            $periode->update(['statut' => 'brouillon', 'validee_par' => null, 'validee_at' => null, 'observations' => $motif]);
        });
    }

    private function exigerModifiable(PeriodePaie $periode): void
    {
        if (! $periode->estModifiable()) {
            throw new \RuntimeException('Cette paie est validée : elle ne se modifie plus.');
        }
    }

    // ══════════════════════════════════════════════════════════════
    // Avances
    // ══════════════════════════════════════════════════════════════

    public function demanderAvance(Agent $agent, float $montant, int $mensualites, string $premiereRetenue, ?string $motif): AvanceSalaire
    {
        if (AvanceSalaire::where('agent_id', $agent->id)->whereIn('statut', ['demandee', 'approuvee'])->exists()) {
            throw new \RuntimeException('Une demande d\'avance de cet agent attend déjà une réponse ou un versement.');
        }

        return AvanceSalaire::create([
            'numero' => $this->finance->numero('AVS', 'avances_salaire'), 'agent_id' => $agent->id, 'date_demande' => today(),
            'montant' => $montant, 'mensualites' => $mensualites, 'premiere_retenue' => $premiereRetenue, 'motif' => $motif,
            'statut' => 'demandee', 'demande_par' => auth()->id(),
        ]);
    }

    public function deciderAvance(AvanceSalaire $avance, bool $accorder, ?string $reponse): void
    {
        if ($avance->statut !== 'demandee') {
            throw new \RuntimeException('Cette demande a déjà reçu sa réponse.');
        }
        if ($accorder && ! auth()->user()->hasRole('super_admin')
            && ($avance->demande_par === auth()->id() || $avance->agent?->user_id === auth()->id())) {
            throw new \RuntimeException('On ne s\'accorde pas une avance à soi-même, ni celle qu\'on a saisie.');
        }

        DB::transaction(function () use ($avance, $accorder, $reponse) {
            $depense = null;
            if ($accorder) {
                $this->finance->verifierPeriodeOuverte(now());
                $depense = Depense::create([
                    'numero' => $this->finance->numero('DEP', 'depenses'), 'date_depense' => today(),
                    'rubrique_id' => $this->rubriqueDepense('SAL'), 'service_id' => $avance->agent->service_id,
                    'libelle' => 'Avance sur salaire '.$avance->numero, 'beneficiaire' => $avance->agent->nom_complet,
                    'montant' => $avance->montant, 'devise' => 'CDF', 'taux_change' => 1, 'montant_cdf' => $avance->montant,
                    'mode_paiement' => $avance->agent->mode_paiement, 'reference_piece' => $avance->numero, 'statut' => 'approuvee',
                    'saisie_par' => $avance->demande_par, 'approuvee_par' => auth()->id(), 'approuvee_at' => now(), 'origine' => 'avance',
                ]);
            }
            $avance->update([
                'statut' => $accorder ? 'approuvee' : 'refusee', 'reponse' => $reponse, 'depense_id' => $depense?->id,
                'decide_par' => auth()->id(), 'decide_le' => now(),
            ]);
        });
    }

    // ══════════════════════════════════════════════════════════════
    // Lecture
    // ══════════════════════════════════════════════════════════════

    /** La paie d'un mois, catégorie par catégorie, comparée au mois d'avant. */
    public function parCategorie(PeriodePaie $periode): Collection
    {
        $lire = fn (?PeriodePaie $p) => $p ? $p->bulletins()->toBase()
            ->selectRaw("COALESCE(categorie_agent_id::text, '') AS cle, MAX(categorie_libelle) AS libelle, COUNT(*) AS effectif, SUM(brut) AS brut,
                SUM(cnss_agent) AS cnss, SUM(ipr) AS ipr, SUM(avances) AS avances, SUM(autres_retenues) AS autres, SUM(net) AS net,
                SUM(cnss_patronale + inpp + onem) AS charges, SUM(CASE WHEN paye_le IS NOT NULL THEN net ELSE 0 END) AS paye")
            ->groupBy('cle')->get()->keyBy('cle') : collect();

        $avant = $lire(PeriodePaie::where('mois', '<', $periode->mois)->orderByDesc('mois')->first());
        $total = (float) $periode->total_brut + (float) $periode->total_charges_patronales;

        return $lire($periode)->map(function ($l) use ($avant, $total) {
            $l->libelle ??= 'Sans catégorie';
            $l->cout = (float) $l->brut + (float) $l->charges;
            $l->part = $total > 0 ? round($l->cout / $total * 100, 1) : 0.0;
            $l->moyen = $l->effectif > 0 ? round((float) $l->net / $l->effectif) : 0.0;
            $precedent = $avant->get($l->cle);
            $l->evolution = $precedent ? $l->cout - ((float) $precedent->brut + (float) $precedent->charges) : null;

            return $l;
        })->sortByDesc('cout')->values();
    }
}
