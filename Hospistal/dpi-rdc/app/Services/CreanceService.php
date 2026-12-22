<?php

namespace App\Services;

use App\Models\Assurance;
use App\Models\EngagementPaiement;
use App\Models\Patient;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Ce qu'on doit à l'hôpital, et depuis quand.
 *
 * Deux débiteurs aux règles différentes : le patient — ticket modérateur de
 * l'assuré, ou totalité pour le patient payant — doit dès la facture, sauf
 * délai accordé ou engagement signé ; l'assurance doit à l'échéance de son
 * contrat, comptée depuis le dépôt du bordereau.
 */
class CreanceService
{
    /** Part qu'on craint de ne pas revoir, par ancienneté. Réglable. */
    public const PROVISIONS = ['non_echu' => 0, '0_30' => 0, '31_60' => 25, '61_90' => 50, 'plus_90' => 100];

    public function __construct(
        private readonly RecouvrementService $recouvrement,
        private readonly ParametreService $parametres,
    ) {}

    /** @return array<string, float> */
    public function tauxProvision(): array
    {
        return array_map('floatval', array_merge(self::PROVISIONS, array_intersect_key((array) $this->parametres->lire('compta_provisions', []), self::PROVISIONS)));
    }

    /** Jours laissés au patient avant que sa facture soit échue. */
    public function delaiPatient(): int
    {
        return max(0, (int) $this->parametres->lire('compta_delai_patient', 0));
    }

    /**
     * La balance âgée d'ensemble : ticket modérateur, patients payants,
     * bordereaux d'assurance, parts d'assurance jamais réclamées.
     *
     * @return array{lignes: array<string, array<string, mixed>>, total: array<string, float>}
     */
    public function synthese(): array
    {
        $vide = array_fill_keys(array_keys(RecouvrementService::TRANCHES), 0.0);
        $lignes = [
            'ticket' => ['libelle' => 'Ticket modérateur (patients assurés)', 'nombre' => 0] + $vide,
            'payant' => ['libelle' => 'Patients payants', 'nombre' => 0] + $vide,
            'assurance' => ['libelle' => 'Assurances — bordereaux émis', 'nombre' => 0] + $vide,
            'a_facturer' => ['libelle' => 'Assurances — part pas encore facturée', 'nombre' => 0] + $vide,
        ];

        $patients = DB::query()->fromSub($this->facturesOuvertes(), 'o')->where('solde', '>', 0.009)
            ->selectRaw('assure, tranche, COUNT(*) AS n, SUM(solde) AS total')->groupBy('assure', 'tranche')->get();
        foreach ($patients as $p) {
            $cle = $p->assure ? 'ticket' : 'payant';
            $lignes[$cle][$p->tranche] += (float) $p->total;
            $lignes[$cle]['nombre'] += (int) $p->n;
        }

        foreach ($this->recouvrement->bordereauxOuverts() as $b) {
            $lignes['assurance'][$b['tranche']] += $b['reste_cdf'];
            $lignes['assurance']['nombre']++;
        }

        $aFacturer = $this->partsNonFacturees();
        $lignes['a_facturer']['non_echu'] = (float) $aFacturer->sum('montant');
        $lignes['a_facturer']['nombre'] = (int) $aFacturer->sum('factures');

        $taux = $this->tauxProvision();
        $total = ['nombre' => 0, 'total' => 0.0, 'echu' => 0.0, 'provision' => 0.0] + $vide;
        foreach ($lignes as $cle => $ligne) {
            $tranches = array_intersect_key($ligne, $vide);
            $ligne['total'] = round(array_sum($tranches), 2);
            $ligne['echu'] = round($ligne['total'] - $ligne['non_echu'], 2);
            $ligne['provision'] = round(array_sum(array_map(fn ($t) => $ligne[$t] * $taux[$t] / 100, array_keys($vide))), 2);
            $lignes[$cle] = $ligne;
            foreach (['nombre', 'total', 'echu', 'provision', ...array_keys($vide)] as $c) {
                $total[$c] += $ligne[$c];
            }
        }

        return ['lignes' => $lignes, 'total' => $total];
    }

    /**
     * Patients débiteurs, du plus gros au plus petit.
     *
     * @param  array{nature?: ?string, tranche?: ?string, recherche?: ?string}  $filtres
     */
    public function patients(array $filtres = [], int $parPage = 30): LengthAwarePaginator
    {
        $page = $this->requetePatients($filtres)->paginate($parPage)->withQueryString();
        $this->completer(collect($page->items()));

        return $page;
    }

    /** La même liste, entière, pour l'export. */
    public function patientsTous(array $filtres = []): Collection
    {
        $lignes = $this->requetePatients($filtres)->get();
        $this->completer($lignes);

        return $lignes;
    }

    private function requetePatients(array $filtres): Builder
    {
        $nature = $filtres['nature'] ?? null;
        $tranche = $filtres['tranche'] ?? null;
        $recherche = trim((string) ($filtres['recherche'] ?? ''));

        return DB::query()->fromSub($this->facturesOuvertes(), 'o')
            ->join('patients AS p', 'p.id', '=', 'o.patient_id')
            ->where('o.solde', '>', 0.009)
            ->when($nature === 'ticket', fn ($q) => $q->where('o.assure', true))
            ->when($nature === 'payant', fn ($q) => $q->where('o.assure', false))
            ->when($tranche === 'echu', fn ($q) => $q->where('o.tranche', '<>', 'non_echu'))
            ->when(isset(RecouvrementService::TRANCHES[$tranche ?? '']), fn ($q) => $q->where('o.tranche', $tranche))
            ->when($recherche !== '', function ($q) use ($recherche) {
                $like = '%'.mb_strtolower($recherche).'%';
                $q->where(fn ($w) => $w->whereRaw('LOWER(p.nom) LIKE ?', [$like])->orWhereRaw('LOWER(p.prenom) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(p.dossier_number) LIKE ?', [$like]));
            })
            ->groupBy('o.patient_id')
            ->selectRaw('o.patient_id, COUNT(*) AS factures, MIN(o.date_facture) AS plus_ancienne, MAX(o.retard) AS retard')
            ->selectRaw('SUM(o.solde) AS total, SUM(CASE WHEN o.assure THEN o.solde ELSE 0 END) AS ticket, SUM(CASE WHEN o.assure THEN 0 ELSE o.solde END) AS payant')
            ->selectRaw("SUM(CASE WHEN o.tranche = 'non_echu' THEN 0 ELSE o.solde END) AS echu")
            ->orderByDesc('total')->orderBy('o.patient_id');
    }

    /** Fiche patient et engagement en cours, lus une fois pour la page. */
    private function completer(Collection $lignes): void
    {
        $ids = $lignes->pluck('patient_id');
        $fiches = Patient::whereIn('id', $ids)->get(['id', 'nom', 'postnom', 'prenom', 'dossier_number', 'telephone'])->keyBy('id');
        $engagements = $this->suivre(EngagementPaiement::whereIn('patient_id', $ids)->where('statut', 'en_cours')->get())->keyBy('patient_id');

        foreach ($lignes as $l) {
            $l->patient = $fiches->get($l->patient_id);
            $l->engagement = $engagements->get($l->patient_id);
        }
    }

    /**
     * Factures encore dues par un patient.
     *
     * @return Collection<int, object>
     */
    public function facturesDuPatient(Patient $patient): Collection
    {
        return DB::query()->fromSub($this->facturesOuvertes([$patient->id]), 'o')
            ->where('solde', '>', 0.009)->orderBy('date_facture')->get();
    }

    public function soldePatient(Patient $patient): float
    {
        return round((float) $this->facturesDuPatient($patient)->sum('solde'), 2);
    }

    /**
     * Où en sont ces engagements : ce qui a été versé depuis la signature,
     * et quelles échéances sont passées sans être couvertes.
     *
     * Le versé se lit sur la dette qui reste des factures d'alors — peu
     * importe que l'argent soit venu du guichet, d'un acompte ou d'un avoir.
     *
     * @param  Collection<int, EngagementPaiement>  $engagements
     * @return Collection<int, EngagementPaiement>
     */
    public function suivre(Collection $engagements): Collection
    {
        if ($engagements->isEmpty()) {
            return $engagements;
        }

        $restes = DB::query()
            ->fromSub($this->facturesOuvertes($engagements->pluck('patient_id')->all()), 'o')
            ->join('engagements_paiement AS e', fn ($j) => $j->on('e.patient_id', '=', 'o.patient_id')->on('o.date_facture', '<=', 'e.created_at'))
            ->whereIn('e.id', $engagements->pluck('id'))
            ->groupBy('e.id')->selectRaw('e.id, SUM(o.solde) AS reste')->pluck('reste', 'id');

        return $engagements->each(function (EngagementPaiement $e) use ($restes) {
            $verse = max(0, round((float) $e->montant_cdf - (float) ($restes[$e->id] ?? 0), 2));
            $disponible = $verse;
            $suivi = [];
            foreach ($e->echeances as $ech) {
                $couvert = min($disponible, (float) $ech['montant']);
                $disponible -= $couvert;
                $manque = round((float) $ech['montant'] - $couvert, 2);
                $suivi[] = (object) [
                    'date' => Carbon::parse($ech['date']), 'montant' => (float) $ech['montant'], 'manque' => $manque,
                    'etat' => $manque <= 0.009 ? 'payee' : (Carbon::parse($ech['date'])->lt(today()) ? 'en_retard' : 'a_venir'),
                ];
            }
            $e->suivi = collect($suivi);
            $e->verse = $verse;
            $e->reste = max(0, round((float) $e->montant_cdf - $verse, 2));
            $e->en_retard = round((float) $e->suivi->where('etat', 'en_retard')->sum('manque'), 2);
            $e->prochaine = $e->suivi->firstWhere('etat', 'a_venir');
        });
    }

    /**
     * Le patient reconnaît sa dette et signe des échéances régulières.
     */
    public function engager(Patient $patient, float $montant, Carbon $premiere, int $nombre, array $infos = []): EngagementPaiement
    {
        $solde = $this->soldePatient($patient);
        if ($solde <= 0) {
            throw new \RuntimeException('Ce patient ne doit rien : il n\'y a pas de dette à reconnaître.');
        }
        if ($montant > $solde + 0.01) {
            throw new \RuntimeException('L\'engagement dépasse la dette du patient ('.number_format($solde, 0, ',', ' ').' FC).');
        }
        $actif = $this->suivre(EngagementPaiement::where('patient_id', $patient->id)->where('statut', 'en_cours')->get())->first(fn ($e) => $e->reste > 0.009);
        if ($actif) {
            throw new \RuntimeException('L\'engagement '.$actif->numero.' court toujours. Annulez-le avant d\'en signer un autre.');
        }

        // Des tranches rondes, la dernière prend le reste.
        $tranche = floor($montant / $nombre);
        $echeances = [];
        for ($i = 0; $i < $nombre; $i++) {
            $echeances[] = [
                'date' => $premiere->copy()->addMonthsNoOverflow($i)->toDateString(),
                'montant' => $i === $nombre - 1 ? round($montant - $tranche * ($nombre - 1), 2) : $tranche,
            ];
        }

        return EngagementPaiement::create([
            'numero' => app(FinanceService::class)->numero('ENG', 'engagements_paiement'),
            'patient_id' => $patient->id, 'date_engagement' => today(), 'montant_cdf' => $montant, 'echeances' => $echeances,
            'garant_nom' => $infos['garant_nom'] ?? null, 'garant_telephone' => $infos['garant_telephone'] ?? null,
            'observations' => $infos['observations'] ?? null, 'statut' => 'en_cours', 'user_id' => auth()->id(),
        ]);
    }

    /**
     * Dette de chaque assurance, ses tranches et ce qu'on ne lui a pas
     * encore réclamé.
     */
    public function assurances(): Collection
    {
        $bordereaux = $this->recouvrement->bordereauxOuverts();
        $aFacturer = $this->partsNonFacturees()->keyBy('assurance_id');
        $taux = $this->tauxProvision();
        $ids = $bordereaux->pluck('assurance.id')->merge($aFacturer->keys())->unique()->filter();

        return Assurance::whereIn('id', $ids)->orderBy('nom')->get()->map(function (Assurance $a) use ($bordereaux, $aFacturer, $taux) {
            $siens = $bordereaux->where('assurance.id', $a->id);
            $ligne = ['assurance' => $a, 'bordereaux' => $siens->count(), 'a_facturer' => (float) ($aFacturer->get($a->id)->montant ?? 0)];
            $provision = 0.0;
            foreach (array_keys(RecouvrementService::TRANCHES) as $t) {
                $ligne[$t] = (float) $siens->where('tranche', $t)->sum('reste_cdf');
                $provision += $ligne[$t] * $taux[$t] / 100;
            }
            $ligne['bordereaux_du'] = (float) $siens->sum('reste_cdf');
            $ligne['echu'] = round($ligne['bordereaux_du'] - $ligne['non_echu'], 2);
            $ligne['total'] = round($ligne['bordereaux_du'] + $ligne['a_facturer'], 2);
            $ligne['provision'] = round($provision, 2);
            $ligne['retard_max'] = max(0, (int) $siens->max('retard'));

            return (object) $ligne;
        })->sortByDesc('total')->values();
    }

    /**
     * Part assureur des factures qu'aucun bordereau ne réclame, par assureur.
     *
     * @return Collection<int, object{assurance_id: string, factures: int, montant: float, plus_ancienne: string}>
     */
    public function partsNonFacturees(?string $assuranceId = null): Collection
    {
        $parts = DB::table('factures AS f')
            ->where('f.assurance_part', '>', 0)->whereNotIn('f.statut', ['annulee', 'brouillon'])
            ->whereNotExists(fn ($q) => $q->from('lignes_facture_convention AS lc')
                ->join('factures_convention AS fc', 'fc.id', '=', 'lc.facture_convention_id')
                ->whereColumn('lc.facture_id', 'f.id')->where('fc.statut', '<>', 'annulee'))
            ->selectRaw('f.date_facture')
            ->selectRaw('(SELECT t.assurance_id FROM facture_tiers_payant t WHERE t.facture_id = f.id AND t.part_assurance > 0 LIMIT 1) AS assurance_id')
            ->selectRaw('GREATEST(0, f.assurance_part - (SELECT COALESCE(SUM(a.montant_assurance), 0) FROM avoirs a WHERE a.facture_id = f.id)) * COALESCE(NULLIF(f.taux_change, 0), 1) AS montant');

        return DB::query()->fromSub($parts, 'x')->where('montant', '>', 0.009)->whereNotNull('assurance_id')
            ->when($assuranceId, fn ($q) => $q->where('assurance_id', $assuranceId))
            ->groupBy('assurance_id')
            ->selectRaw('assurance_id, COUNT(*) AS factures, SUM(montant) AS montant, MIN(date_facture) AS plus_ancienne')
            ->get();
    }

    /** Ce que les patients doivent encore sur les factures de ces jours-là. */
    public function resteDu(string $du, string $au): float
    {
        return (float) DB::query()->fromSub($this->facturesOuvertes(), 'o')->whereBetween('date_facture', [$du, $au])->sum('solde');
    }

    /**
     * Factures ouvertes et ce que le patient y doit encore, en francs, avec
     * leur retard. Une seule requête, quel que soit le nombre de dossiers.
     */
    private function facturesOuvertes(?array $patients = null): Builder
    {
        $delai = $this->delaiPatient();
        $taux = 'COALESCE(NULLIF(f.taux_change, 0), 1)';

        $soldes = DB::table('factures AS f')
            ->whereIn('f.statut', ['emise', 'partiellement_payee'])
            ->when($patients !== null, fn ($q) => $q->whereIn('f.patient_id', $patients))
            ->leftJoinLateral(DB::table('avoirs')->whereColumn('avoirs.facture_id', 'f.id')
                ->selectRaw('COALESCE(SUM(montant_patient), 0) AS patient, COALESCE(SUM(credit_patient), 0) AS credit'), 'a')
            ->leftJoinLateral(DB::table('paiements')->whereColumn('paiements.facture_id', 'f.id')
                ->selectRaw('COALESCE(SUM(montant_cdf), 0) AS cdf'), 'pa')
            ->selectRaw("f.id AS facture_id, f.numero_facture, f.patient_id, f.date_facture, f.assurance_nom, f.type_prise_en_charge = 'assurance' AS assure")
            ->selectRaw("(f.patient_part - a.patient) * {$taux} AS part_patient")
            ->selectRaw("GREATEST(0, ROUND((f.patient_part - a.patient - f.acompte_impute + a.credit) * {$taux} - pa.cdf, 2)) AS solde")
            // Sans délai accordé, le patient doit dès le jour même.
            ->selectRaw($delai > 0
                ? '(?::date - f.date_facture::date) - '.$delai.' AS retard'
                : 'GREATEST(1, ?::date - f.date_facture::date) AS retard', [today()->toDateString()]);

        return DB::query()->fromSub($soldes, 's')
            ->selectRaw('s.*')
            ->selectRaw("CASE WHEN retard <= 0 THEN 'non_echu' WHEN retard <= 30 THEN '0_30' WHEN retard <= 60 THEN '31_60' WHEN retard <= 90 THEN '61_90' ELSE 'plus_90' END AS tranche");
    }
}
