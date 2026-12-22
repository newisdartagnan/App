<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * La production de l'hôpital : ce qu'il a facturé, et à qui.
 *
 * Trois payeurs, qu'on ne confond jamais :
 *  - l'assurance, pour la part qu'elle couvre ;
 *  - l'assuré, pour son ticket modérateur ;
 *  - le patient payant, qui règle tout.
 *
 * Tout est net des avoirs passés sur les factures de la période, en francs
 * congolais au taux figé de chaque facture : la production d'ici et le
 * « facturé » du tableau de recouvrement sont le même chiffre.
 */
class ProductionService
{
    public const AXES = [
        'service' => 'Service producteur', 'acte' => 'Type de prestation', 'payeur' => 'Payeur',
        'medecin' => 'Médecin', 'mois' => 'Mois', 'jour' => 'Jour',
    ];

    public const ACTES = [
        'consultation' => 'Consultations', 'medicament' => 'Médicaments', 'examen_labo' => 'Examens de laboratoire',
        'imagerie' => 'Imagerie', 'acte_chirurgical' => 'Actes chirurgicaux', 'hospitalisation' => 'Hospitalisation',
        'diete' => 'Diète', 'dialyse' => 'Dialyse', 'transfusion' => 'Transfusion', 'autre' => 'Autres prestations',
    ];

    /** Un taux nul viendrait d'une reprise de données : il vaut un. */
    private const TAUX = 'COALESCE(NULLIF(f.taux_change, 0), 1)';

    /** Le net d'une facture de factureNet(), à placer dans SUM(). */
    public const NET = '(f.total_ttc - COALESCE(a.total, 0)) * '.self::TAUX;

    /**
     * Totaux de la période, lus sur l'en-tête des factures.
     *
     * @return array{factures: int, patients: int, brut: float, avoirs: float, net: float, assurance: float, ticket: float, payant: float}
     */
    public function totaux(string $du, string $au): array
    {
        $t = $this->factures($du, $au)
            ->leftJoinLateral(
                DB::table('avoirs')->whereColumn('avoirs.facture_id', 'f.id')
                    ->selectRaw('COALESCE(SUM(montant_total), 0) AS total, COALESCE(SUM(montant_patient), 0) AS patient, COALESCE(SUM(montant_assurance), 0) AS assurance'),
                'a'
            )
            ->selectRaw('COUNT(*) AS factures, COUNT(DISTINCT f.patient_id) AS patients')
            ->selectRaw('COALESCE(SUM(f.total_ttc * '.self::TAUX.'), 0) AS brut')
            ->selectRaw('COALESCE(SUM(a.total * '.self::TAUX.'), 0) AS avoirs')
            ->selectRaw('COALESCE(SUM((f.assurance_part - a.assurance) * '.self::TAUX.'), 0) AS assurance')
            ->selectRaw("COALESCE(SUM((f.patient_part - a.patient) * ".self::TAUX.") FILTER (WHERE f.type_prise_en_charge = 'assurance'), 0) AS ticket")
            ->selectRaw("COALESCE(SUM((f.patient_part - a.patient) * ".self::TAUX.") FILTER (WHERE f.type_prise_en_charge <> 'assurance'), 0) AS payant")
            ->first();

        return [
            'factures' => (int) $t->factures, 'patients' => (int) $t->patients,
            'brut' => round((float) $t->brut, 2), 'avoirs' => round((float) $t->avoirs, 2),
            'net' => round((float) $t->brut - (float) $t->avoirs, 2),
            'assurance' => round((float) $t->assurance, 2), 'ticket' => round((float) $t->ticket, 2), 'payant' => round((float) $t->payant, 2),
        ];
    }

    /**
     * Production ventilée selon un axe, ligne de facture par ligne de facture.
     *
     * @return Collection<int, object{cle: string, libelle: string, actes: int, brut: float, avoirs: float, net: float, assurance: float, ticket: float, payant: float, part: float}>
     */
    public function par(string $axe, string $du, string $au, ?string $acte = null): Collection
    {
        $lignes = $this->lignes($du, $au)
            ->when($acte, fn ($q) => $q->where('l.type', $acte));

        $lignes = match ($axe) {
            'acte' => $lignes->selectRaw('l.type AS cle'),
            'payeur' => $lignes->leftJoin('assurances AS ass', 'ass.id', '=', 'tp.assurance_id')
                ->selectRaw("CASE WHEN f.type_prise_en_charge = 'assurance' THEN COALESCE(ass.nom, f.assurance_nom, 'Assurance non précisée') ELSE f.type_prise_en_charge END AS cle"),
            'medecin' => $lignes->leftJoin('visits AS v', 'v.id', '=', 'f.visit_id')
                ->leftJoin('users AS u', 'u.id', '=', DB::raw('COALESCE(v.consultation_par, (SELECT c.user_id FROM consultations c WHERE c.visit_id = v.id ORDER BY c.date_consultation LIMIT 1))'))
                ->selectRaw("COALESCE(NULLIF(TRIM(CONCAT(u.nom, ' ', u.prenom)), ''), 'Sans médecin') AS cle"),
            'mois' => $lignes->selectRaw("TO_CHAR(f.date_facture, 'YYYY-MM') AS cle"),
            'jour' => $lignes->selectRaw("TO_CHAR(f.date_facture, 'YYYY-MM-DD') AS cle"),
            default => $lignes->leftJoin('visits AS v', 'v.id', '=', 'f.visit_id')
                ->leftJoin('services AS s', 's.id', '=', 'v.service_id')
                ->selectRaw("CASE l.type
                    WHEN 'medicament' THEN 'Pharmacie' WHEN 'examen_labo' THEN 'Laboratoire' WHEN 'imagerie' THEN 'Imagerie'
                    WHEN 'acte_chirurgical' THEN 'Bloc opératoire' WHEN 'dialyse' THEN 'Dialyse' WHEN 'transfusion' THEN 'Banque de sang'
                    WHEN 'diete' THEN 'Diète'
                    ELSE COALESCE(s.nom, CASE WHEN v.type = 'urgence' THEN 'Urgences' ELSE 'Consultations externes' END) END AS cle"),
        };

        $resultat = DB::query()->fromSub($lignes, 'x')
            ->selectRaw('cle, COUNT(*) AS actes, SUM(brut) AS brut, SUM(avoir) AS avoirs, SUM(brut - avoir) AS net')
            ->selectRaw('SUM(part_assurance) AS assurance')
            ->selectRaw('SUM(CASE WHEN assure THEN brut - avoir - part_assurance ELSE 0 END) AS ticket')
            ->selectRaw('SUM(CASE WHEN assure THEN 0 ELSE brut - avoir - part_assurance END) AS payant')
            ->groupBy('cle')->get();

        $total = (float) $resultat->sum('net');
        $resultat = $resultat->map(fn ($r) => (object) [
            'cle' => $r->cle, 'libelle' => $this->libelle($axe, (string) $r->cle), 'actes' => (int) $r->actes,
            'brut' => (float) $r->brut, 'avoirs' => (float) $r->avoirs, 'net' => (float) $r->net,
            'assurance' => (float) $r->assurance, 'ticket' => (float) $r->ticket, 'payant' => (float) $r->payant,
            'part' => $total > 0 ? round((float) $r->net / $total * 100, 1) : 0.0,
        ]);

        return in_array($axe, ['mois', 'jour'], true)
            ? $resultat->sortBy('cle')->values()
            : $resultat->sortByDesc('net')->values();
    }

    /**
     * Les douze derniers mois, mois vides compris : un creux doit se voir.
     *
     * @return Collection<int, object>
     */
    public function tendance(Carbon $jusquA, int $mois = 12): Collection
    {
        $debut = $jusquA->copy()->startOfMonth()->subMonths($mois - 1);
        $lu = $this->par('mois', $debut->toDateString(), $jusquA->toDateString())->keyBy('cle');

        return collect(range(0, $mois - 1))->map(function ($i) use ($debut, $lu) {
            $m = $debut->copy()->addMonths($i);

            return $lu->get($m->format('Y-m')) ?? (object) [
                'cle' => $m->format('Y-m'), 'libelle' => $this->libelle('mois', $m->format('Y-m')), 'actes' => 0,
                'brut' => 0.0, 'avoirs' => 0.0, 'net' => 0.0, 'assurance' => 0.0, 'ticket' => 0.0, 'payant' => 0.0, 'part' => 0.0,
            ];
        });
    }

    /**
     * Factures et leurs avoirs, pour tracer le facturé net dans le temps : à
     * borner sur f.date_facture et à sommer avec NET.
     */
    public function factureNet(): Builder
    {
        return DB::table('factures AS f')->where('f.statut', '<>', 'brouillon')
            ->leftJoinSub(DB::table('avoirs')->selectRaw('facture_id, SUM(montant_total) AS total')->groupBy('facture_id'), 'a', 'a.facture_id', '=', 'f.id');
    }

    /** Deux dates, ou deux instants pour s'arrêter à une heure précise. */
    private function factures(string $du, string $au): Builder
    {
        return DB::table('factures AS f')
            ->whereBetween('f.date_facture', [strlen($du) > 10 ? $du : $du.' 00:00:00', strlen($au) > 10 ? $au : $au.' 23:59:59.999'])
            ->where('f.statut', '<>', 'brouillon');
    }

    /** Les lignes de facture de la période, avec ce que l'assureur et les avoirs en prennent. */
    private function lignes(string $du, string $au): Builder
    {
        return $this->factures($du, $au)
            ->join('lignes_facture AS l', 'l.facture_id', '=', 'f.id')
            ->leftJoinLateral(
                DB::table('facture_tiers_payant AS t')->whereColumn('t.ligne_facture_id', 'l.id')
                    ->selectRaw('SUM(t.part_assurance) AS part, MIN(t.assurance_id::text)::uuid AS assurance_id'),
                'tp'
            )
            ->leftJoinLateral(
                DB::table('lignes_avoir AS la')->whereColumn('la.ligne_facture_id', 'l.id')
                    ->selectRaw('COALESCE(SUM(la.montant), 0) AS montant, COALESCE(SUM(la.montant_assurance), 0) AS assurance'),
                'av'
            )
            ->selectRaw("f.type_prise_en_charge = 'assurance' AS assure")
            ->selectRaw('l.total_ligne * '.self::TAUX.' AS brut')
            ->selectRaw('av.montant * '.self::TAUX.' AS avoir')
            // Une facture reprise d'un ancien système porte sa part assureur
            // en en-tête, sans détail par ligne : on la répartit au prorata.
            ->selectRaw('(COALESCE(tp.part, CASE WHEN f.assurance_part > 0 AND f.total_ttc > 0
                AND NOT EXISTS (SELECT 1 FROM facture_tiers_payant t2 WHERE t2.facture_id = f.id)
                THEN f.assurance_part * l.total_ligne / f.total_ttc ELSE 0 END) - av.assurance) * '.self::TAUX.' AS part_assurance');
    }

    private function libelle(string $axe, string $cle): string
    {
        return match ($axe) {
            'acte' => self::ACTES[$cle] ?? ucfirst(str_replace('_', ' ', $cle)),
            'payeur' => ['prive' => 'Patients privés', 'indigent' => 'Indigents', 'fonctionnaire' => 'Fonctionnaires', 'autre' => 'Autres patients'][$cle] ?? $cle,
            'mois' => Carbon::createFromFormat('Y-m-d', $cle.'-01')->locale('fr')->translatedFormat('M Y'),
            'jour' => Carbon::parse($cle)->format('d/m/Y'),
            default => $cle,
        };
    }
}
