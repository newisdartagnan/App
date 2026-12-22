<?php

namespace App\Services;

use App\Models\Lit;
use App\Models\TypeExamen;
use App\Models\Visit;
use App\Support\PeriodeStatistique;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Les chiffres du pilotage : passages, lits, examens, pharmacie.
 *
 * La base compte, l'application met en forme. Charger les passages un à un
 * tenait pour un mois ; une année d'un grand hôpital en fait cent mille.
 *
 * Un même critère (« ce service, le lundi, à neuf heures ») sert à compter et
 * à lister : la liste ouverte depuis un graphique fait toujours son chiffre.
 */
class StatistiqueService
{
    /** Tranches d'âge, à la date du passage et non à celle d'aujourd'hui. */
    public const TRANCHES_AGE = [
        '0-4 ans' => [0, 4], '5-14 ans' => [5, 14], '15-24 ans' => [15, 24],
        '25-44 ans' => [25, 44], '45-64 ans' => [45, 64], '65 ans et +' => [65, 200],
    ];

    public const TYPES_PASSAGE = [
        'consultation_externe' => 'Consultations externes', 'urgence' => 'Urgences', 'hospitalisation' => 'Hospitalisations',
        'chirurgie' => 'Chirurgie', 'accouchement' => 'Accouchements', 'visite_domicile' => 'Visites à domicile',
    ];

    public const JOURS = [1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 7 => 'Dimanche'];

    public const SEXES = ['F' => 'Féminin', 'M' => 'Masculin', 'autre' => 'Non précisé'];

    public const PRISES_EN_CHARGE = ['prive' => 'Privé', 'indigent' => 'Indigents', 'fonctionnaire' => 'Fonctionnaires', 'autre' => 'Autres'];

    public const ETAPES_EXAMEN = [
        'prescrit' => 'Prescrits', 'preleve' => 'Prélevés', 'en_analyse' => 'En analyse',
        'resultat_disponible' => 'Résultat à valider', 'valide' => 'Validés', 'annule' => 'Annulés',
    ];

    /** Heures entre la prescription et le résultat. */
    public const DELAIS = ['1' => 'Moins d\'une heure', '2' => '1 à 2 h', '4' => '2 à 4 h', '8' => '4 à 8 h', '24' => '8 à 24 h', 'plus' => 'Plus d\'un jour'];

    public const MOUVEMENTS = [
        'entree' => 'Entrées', 'transfert_entree' => 'Transferts reçus', 'transfert_sortie' => 'Sorties vers une officine',
        'sortie_dispensation' => 'Dispensations', 'sortie_peremption' => 'Destructions, péremptions', 'sortie_perte' => 'Pertes',
        'ajustement_inventaire' => 'Ajustements d\'inventaire',
    ];

    /** Ce par quoi un passage se compte et se filtre. */
    private const AXES = [
        'type' => 'v.type',
        'service' => 'v.service_id::text',
        'specialite' => 'v.type_consultation_id::text',
        'prise_en_charge' => "CASE WHEN p.type_prise_en_charge = 'assurance' THEN COALESCE(NULLIF(TRIM(p.assurance_nom), ''), 'Assurance non précisée') ELSE p.type_prise_en_charge END",
        'medecin' => 'COALESCE(v.consultation_par, (SELECT c.user_id FROM consultations c WHERE c.visit_id = v.id ORDER BY c.date_consultation LIMIT 1))::text',
        'sexe' => "CASE WHEN p.sexe IN ('F', 'M') THEN p.sexe ELSE 'autre' END",
        'jour_semaine' => 'EXTRACT(ISODOW FROM v.date_entree)::int::text',
        'heure' => 'EXTRACT(HOUR FROM v.date_entree)::int::text',
        'issue' => "COALESCE(v.mode_sortie, 'inconnu')",
    ];

    private const AXES_EXAMEN = [
        'etape' => 'e.statut',
        'operateur' => 'e.laborantin_id::text',
        'urgent' => "CASE WHEN e.urgence THEN '1' ELSE '0' END",
        'delai' => "CASE WHEN e.date_resultat IS NULL OR e.date_resultat < e.date_prescription THEN NULL
            WHEN e.date_resultat - e.date_prescription < INTERVAL '1 hour' THEN '1' WHEN e.date_resultat - e.date_prescription < INTERVAL '2 hours' THEN '2'
            WHEN e.date_resultat - e.date_prescription < INTERVAL '4 hours' THEN '4' WHEN e.date_resultat - e.date_prescription < INTERVAL '8 hours' THEN '8'
            WHEN e.date_resultat - e.date_prescription <= INTERVAL '1 day' THEN '24' ELSE 'plus' END",
    ];

    public const SEJOUR_OUBLIE = 90;

    /** Une hospitalisation compte les deux jours extrêmes, comme sur la facture. */
    private const DUREE = '(FLOOR(EXTRACT(EPOCH FROM (v.date_sortie - v.date_entree)) / 86400) + 1)';

    // ── Passages ────────────────────────────────────────────────────────

    /** @return list<string> */
    public static function axes(): array
    {
        return [...array_keys(self::AXES), 'age'];
    }

    /** @return list<string> */
    public static function axesExamen(): array
    {
        return [...array_keys(self::AXES_EXAMEN), 'type_examen', 'unite'];
    }

    /**
     * Les passages d'un critère : entrés dans la période, ou hospitalisés
     * sortis dans la période (`sorties`).
     *
     * @param  array<string, string>  $filtres  axe => valeur ; « aucun » pour l'absence de valeur
     */
    public function passages(string $du, string $au, array $filtres = [], string $quoi = 'entrees'): Builder
    {
        return $this->filtrer($this->base($quoi)->whereBetween($this->colonne($quoi), [$du, $au]), $filtres, fn ($axe) => $this->axe($axe));
    }

    /** @return Collection<int, object{cle: ?string, libelle: string, n: int, avant: int}> du plus grand au plus petit */
    public function compter(string $axe, PeriodeStatistique $p, string $quoi = 'entrees'): Collection
    {
        [$q, $cle] = [$this->base($quoi), $this->axe($axe)];
        if ($axe === 'medecin') {
            // Chercher la consultation passage par passage prend deux secondes sur
            // un an d'activité ; la joindre une fois pour toutes, le quart.
            $q->leftJoinSub('SELECT DISTINCT ON (visit_id) visit_id, user_id FROM consultations ORDER BY visit_id, date_consultation', 'c', 'c.visit_id', '=', 'v.id');
            $cle = 'COALESCE(v.consultation_par, c.user_id)::text';
        }

        return $this->nommer($axe, $this->ventiler($q, $this->colonne($quoi), $cle, 'COUNT(*)', $p));
    }

    /**
     * Passages par point de la courbe, cette période et celle d'avant.
     *
     * @return array{0: list<?int>, 1: ?list<int>}
     */
    public function serie(PeriodeStatistique $p, string $quoi = 'entrees'): array
    {
        return $this->courbe($p, fn () => $this->base($quoi), $this->colonne($quoi));
    }

    /** @return array<string, list<?float>> par type de passage */
    public function serieParType(PeriodeStatistique $p): array
    {
        $lues = $this->base('entrees')->whereBetween('v.date_entree', $p->bornes())
            ->selectRaw($p->rang('v.date_entree').' AS rang, v.type, COUNT(*) AS n')->groupBy('rang', 'v.type')->get()->groupBy('type');

        return $lues->map(fn ($l) => $this->remplir($p->intervalles(), $l->pluck('n', 'rang')))->all();
    }

    /**
     * Arrivées par jour de la semaine et par heure, en moyenne d'un tel jour.
     *
     * @return array{moyennes: array<int, list<float>>, totaux: array<int, list<int>>, jours: array<int, int>}
     */
    public function affluence(PeriodeStatistique $p): array
    {
        $lues = $this->base('entrees')->whereBetween('v.date_entree', $p->bornes())
            ->selectRaw('EXTRACT(ISODOW FROM v.date_entree)::int AS jour, EXTRACT(HOUR FROM v.date_entree)::int AS heure, COUNT(*) AS n')
            ->groupBy('jour', 'heure')->get()->groupBy('jour')->map->pluck('n', 'heure');

        // Quatre lundis et cinq mardis dans le mois : la moyenne les met à égalité.
        [$entieres, $reste] = [intdiv($p->jours(), 7), $p->jours() % 7];
        $combien = array_fill_keys(array_keys(self::JOURS), $entieres);
        for ($i = 0; $i < $reste; $i++) {
            $combien[$p->du->addDays($i)->isoWeekday()]++;
        }
        $totaux = array_map(fn ($j) => array_map(fn ($h) => (int) ($lues[$j][$h] ?? 0), range(0, 23)), array_combine($k = array_keys(self::JOURS), $k));

        return ['totaux' => $totaux, 'jours' => $combien,
            'moyennes' => array_map(fn ($j) => array_map(fn ($n) => $combien[$j] > 0 ? round($n / $combien[$j], 2) : 0.0, $totaux[$j]), array_combine($k, $k))];
    }

    /** @return array<string, array<string, int>> tranche => sexe => passages */
    public function pyramide(PeriodeStatistique $p): array
    {
        $lues = $this->base('entrees')->whereBetween('v.date_entree', $p->bornes())
            ->selectRaw($this->axe('age').' AS age, '.$this->axe('sexe').' AS sexe, COUNT(*) AS n')->groupBy('age', 'sexe')->get()->groupBy('age');

        return collect(self::TRANCHES_AGE)->map(fn ($b, $t) => array_map(fn ($s) => (int) ($lues->get($t)?->firstWhere('sexe', $s)?->n ?? 0), array_combine($k = array_keys(self::SEXES), $k)))->all();
    }

    // ── Lits et séjours ─────────────────────────────────────────────────

    /** Séjours terminés dans la période : c'est à la sortie qu'une durée se connaît. */
    public function sejours(PeriodeStatistique $p, bool $avant = false): object
    {
        $s = $this->passages(...[...$p->bornes($avant), [], 'sorties'])
            ->selectRaw('COUNT(*) AS n, ROUND(AVG('.self::DUREE."), 1) AS duree, COUNT(*) FILTER (WHERE v.mode_sortie = 'deces') AS deces")->first();

        return (object) ['n' => (int) $s->n, 'duree' => (float) $s->duree, 'deces' => (int) $s->deces];
    }

    /** @return Collection<int, object{cle: ?string, libelle: string, n: float, avant: float}> durée moyenne, en jours */
    public function dureeParService(PeriodeStatistique $p): Collection
    {
        return $this->nommer('service', $this->ventiler($this->base('sorties'), 'v.date_sortie', $this->axe('service'), 'ROUND(AVG('.self::DUREE.'), 1)', $p));
    }

    /**
     * Patients hospitalisés chaque nuit, service par service.
     *
     * Le lit s'efface de la fiche à la sortie : on ne peut pas relire les lits
     * d'hier. On reconstitue donc chaque séjour, transferts compris. Un patient
     * présent à minuit compte pour la journée ; aujourd'hui, ceux qui y sont.
     *
     * @return array<string, list<int>> service => nombre par jour ; la clé vide pour « sans service »
     */
    public function recensement(CarbonImmutable $du, CarbonImmutable $au): array
    {
        [$a, $b] = [$du->toDateString(), $au->toDateString()];
        $jours = (int) $du->diffInDays($au) + 1;

        // Un séjour ajoute un à son arrivée et retire un à son départ.
        $lues = DB::query()->fromSub($this->etapes($a, $b), 'e')
            ->crossJoin(DB::raw("LATERAL (VALUES (GREATEST(e.debut::date, DATE '{$a}'), 1), (e.fin::date, -1)) AS m(jour, sens)"))
            ->whereNotNull('m.jour')->whereBetween('m.jour', [$a, $b])
            ->selectRaw("COALESCE(e.service_id::text, '') AS service, (m.jour - DATE '{$a}') AS rang, SUM(m.sens) AS n")
            ->groupBy('service', 'rang')->get()->groupBy('service');

        return $lues->map(function ($l) use ($jours) {
            $pas = $l->pluck('n', 'rang');
            $n = 0;

            return array_map(function ($i) use ($pas, &$n) {
                return max(0, $n += (int) ($pas[$i] ?? 0));
            }, range(0, $jours - 1));
        })->all();
    }

    /** Les séjours présents une nuit donnée, pour ouvrir la liste derrière une case. */
    public function presents(string $jour, ?string $service): Builder
    {
        $ids = DB::query()->fromSub($this->etapes($jour, $jour), 'e')->select('e.visit_id')
            ->where(fn ($q) => $q->whereNull('e.fin')->orWhereRaw('e.fin::date > ?', [$jour]))
            ->when($service !== null, fn ($q) => $service === 'aucun' ? $q->whereNull('e.service_id') : $q->whereRaw('e.service_id::text = ?', [$service]));

        return $this->base('entrees')->whereIn('v.id', $ids);
    }

    /** L'arrivée la plus ancienne : avant elle, il n'y a rien à comparer. */
    public function premierJour(): ?string
    {
        return DB::table('visits')->min('date_entree');
    }

    /**
     * Hospitalisés depuis plus de trois mois sans sortie notée. Le plus souvent
     * un départ oublié : il gonfle l'occupation chaque jour.
     */
    public function oublies(): Builder
    {
        return $this->base('sorties')->where('v.statut', '<>', 'termine')->whereNull('v.date_sortie')->where('v.date_entree', '<', now()->subDays(self::SEJOUR_OUBLIE));
    }

    /** @return array<string, int> service => lits */
    public function litsParService(): array
    {
        return Lit::selectRaw('service_id, COUNT(*) AS n')->groupBy('service_id')->pluck('n', 'service_id')->map(fn ($n) => (int) $n)->all();
    }

    /** @return Collection<int, array{service: object, lits: int, occupes: int, taux: float}> à l'instant */
    public function occupationParService(): Collection
    {
        return DB::table('services AS s')->join('lits AS l', 'l.service_id', '=', 's.id')->where('s.is_active', true)
            ->selectRaw("s.id, s.nom, COUNT(*) AS lits, COUNT(*) FILTER (WHERE l.statut = 'occupe') AS occupes")
            ->groupBy('s.id', 's.nom')->orderBy('s.nom')->get()
            ->map(fn ($s) => ['service' => $s, 'lits' => (int) $s->lits, 'occupes' => (int) $s->occupes, 'taux' => round($s->occupes / $s->lits * 100, 1)]);
    }

    // ── Laboratoire et imagerie ─────────────────────────────────────────

    /**
     * Les deux plateaux partagent la table mais ne se regardent pas ensemble :
     * un bilan sanguin et un scanner ne se comptent pas par le même personnel.
     *
     * @param  array<string, string>  $filtres
     */
    public function examens(string $domaine, string $du, string $au, array $filtres = []): Builder
    {
        $q = $this->baseExamens($domaine)->whereBetween('e.date_prescription', [$du, $au]);
        foreach (['type_examen', 'unite'] as $axe) {
            if (isset($filtres[$axe])) {
                $types = $axe === 'type_examen' ? [$filtres[$axe]] : $this->typesExamen()->filter(fn ($t) => $this->unite($t, $domaine) === $filtres[$axe])->keys()->all();
                $q->whereExists(fn ($r) => $r->from('resultats_examens AS r')->whereColumn('r.examen_id', 'e.id')->whereIn(DB::raw('r.type_examen_id::text'), $types));
                unset($filtres[$axe]);
            }
        }

        return $this->filtrer($q, $filtres, fn ($axe) => self::AXES_EXAMEN[$axe]);
    }

    /** @return Collection<int, object{cle: ?string, libelle: string, n: int, avant: int}> */
    public function compterExamens(string $domaine, string $axe, PeriodeStatistique $p): Collection
    {
        return $this->nommer($axe, $this->ventiler($this->baseExamens($domaine), 'e.date_prescription', self::AXES_EXAMEN[$axe], 'COUNT(*)', $p));
    }

    /**
     * Les bons qui demandent telle analyse, ou une analyse de telle unité. Un
     * bon de trois analyses de biochimie compte une fois en biochimie.
     *
     * @return array{type_examen: Collection, unite: Collection}
     */
    public function compterAnalyses(string $domaine, PeriodeStatistique $p): array
    {
        $types = $this->typesExamen();
        $lire = fn (string $cle) => $this->ventiler($this->baseExamens($domaine)->join('resultats_examens AS r', 'r.examen_id', '=', 'e.id'),
            'e.date_prescription', $cle, 'COUNT(DISTINCT e.id)', $p);
        $lignes = $lire('r.type_examen_id::text');

        // L'unité se déduit du catalogue, en PHP : on la traduit en SQL pour les
        // seules analyses rencontrées.
        $citer = fn (string $t) => DB::getPdo()->quote($t);
        $cas = $lignes->pluck('cle')->filter()->groupBy(fn ($id) => $this->unite($types->get($id), $domaine))
            ->map(fn ($ids, $u) => 'WHEN r.type_examen_id::text IN ('.$ids->map($citer)->implode(', ').') THEN '.$citer((string) $u))->implode(' ');
        $unites = $cas === '' ? collect() : $lire("CASE {$cas} END");

        return ['unite' => $unites, 'type_examen' => $lignes->each(fn ($l) => $l->libelle = $types->get($l->cle)?->libelle ?? 'Examen retiré')];
    }

    /** @return array{0: list<?int>, 1: ?list<int>} */
    public function serieExamens(string $domaine, PeriodeStatistique $p): array
    {
        return $this->courbe($p, fn () => $this->baseExamens($domaine), 'e.date_prescription');
    }

    /**
     * Le délai donné est la médiane : la moitié des patients attendent moins.
     * Un seul résultat rendu au bout d'un mois fausserait la moyenne.
     */
    public function chiffresExamens(string $domaine, PeriodeStatistique $p, bool $avant = false): object
    {
        $delai = 'EXTRACT(EPOCH FROM (e.date_resultat - e.date_prescription)) / 3600';
        $c = $this->examens($domaine, ...$p->bornes($avant))
            ->selectRaw("COUNT(*) AS total, COUNT(*) FILTER (WHERE e.urgence) AS urgents, COUNT(*) FILTER (WHERE e.statut = 'valide') AS valides")
            ->selectRaw("COUNT(*) FILTER (WHERE COALESCE(e.conclusion, '') <> '') AS comptes_rendus")
            ->selectRaw("percentile_cont(0.5) WITHIN GROUP (ORDER BY {$delai}) FILTER (WHERE e.date_resultat >= e.date_prescription) AS median")
            ->selectRaw("AVG({$delai}) FILTER (WHERE e.date_resultat >= e.date_prescription) AS moyen")->first();

        return (object) ['total' => (int) $c->total, 'urgents' => (int) $c->urgents, 'valides' => (int) $c->valides, 'comptes_rendus' => (int) $c->comptes_rendus,
            'median' => $c->median === null ? null : round((float) $c->median, 1), 'moyen' => $c->moyen === null ? null : round((float) $c->moyen, 1)];
    }

    // ── Pharmacie ───────────────────────────────────────────────────────

    /**
     * Les unités sorties pour de bon. Un transfert vers une officine reste
     * dans l'hôpital : il ne compte pas.
     *
     * @return Collection<int, object{cle: ?string, libelle: string, n: float, avant: float}>
     */
    public function compterSorties(string $axe, PeriodeStatistique $p): Collection
    {
        $colonne = ['officine' => 'm.officine_id::text', 'medicament' => 'm.medicament_id::text'][$axe];

        return $this->nommer($axe, $this->ventiler($this->baseSorties(), 'm.created_at', $colonne, 'SUM(ABS(m.quantite))', $p));
    }

    public function compterMouvements(PeriodeStatistique $p): Collection
    {
        return $this->nommer('mouvement', $this->ventiler(DB::table('mouvements_stock AS m'), 'm.created_at', 'm.type', 'COUNT(*)', $p));
    }

    /** @return array{0: list<?float>, 1: ?list<float>} */
    public function serieSorties(PeriodeStatistique $p): array
    {
        return $this->courbe($p, fn () => $this->baseSorties(), 'm.created_at', 'SUM(ABS(m.quantite))');
    }

    // ── Outils ──────────────────────────────────────────────────────────

    /**
     * Une somme par point de courbe, sur deux périodes. Un jour sans rien vaut
     * zéro ; une heure pas encore venue ne vaut rien.
     *
     * @return array{0: list<int|float|null>, 1: ?list<int|float|null>}
     */
    public function courbe(PeriodeStatistique $p, callable $requete, string $colonne, string $mesure = 'COUNT(*)'): array
    {
        $lire = fn (bool $avant) => $this->remplir($p->intervalles($avant), $requete()->whereBetween($colonne, $p->bornes($avant, true))
            ->selectRaw($p->rang($colonne, $avant)." AS rang, {$mesure} AS n")->groupBy('rang')->pluck('n', 'rang'));

        return [$lire(false), $p->compare() ? $lire(true) : null];
    }

    /** @param  Collection<int, mixed>  $lues  rang => valeur */
    private function remplir(array $intervalles, Collection $lues): array
    {
        return array_map(fn ($i, $rang) => $i['futur'] ? null : (float) ($lues[$rang] ?? 0), $intervalles, array_keys($intervalles));
    }

    /** La même mesure sur la période et sur celle d'avant, en une lecture. */
    private function ventiler(Builder $q, string $colonne, string $cle, string $mesure, PeriodeStatistique $p): Collection
    {
        $b = $p->bornes();
        $a = $p->compare() ? $p->bornes(true) : null;
        // AVG, SUM ou COUNT, arrondis ou non : le filtre suit la parenthèse de l'agrégat.
        $filtre = fn (array $x) => (string) preg_replace('/((?:COUNT|SUM|AVG)(\((?:[^()]|(?2))*\)))/', "$1 FILTER (WHERE {$colonne} BETWEEN '{$x[0]}' AND '{$x[1]}')", $mesure);

        return $q->where(fn ($w) => $w->whereBetween($colonne, $b)->when($a, fn ($w) => $w->orWhereBetween($colonne, $a)))
            ->selectRaw("{$cle} AS cle, COALESCE({$filtre($b)}, 0) AS n, ".($a ? "COALESCE({$filtre($a)}, 0)" : '0').' AS avant')
            ->groupBy('cle')->get()
            ->map(fn ($l) => (object) ['cle' => $l->cle, 'libelle' => (string) $l->cle, 'n' => (float) $l->n, 'avant' => (float) $l->avant])
            ->sortBy([['n', 'desc'], ['avant', 'desc']])->values();
    }

    private function filtrer(Builder $q, array $filtres, callable $expression): Builder
    {
        foreach ($filtres as $axe => $valeur) {
            $valeur === 'aucun' ? $q->whereRaw('('.$expression($axe).') IS NULL') : $q->whereRaw('('.$expression($axe).') = ?', [$valeur]);
        }

        return $q;
    }

    private function base(string $quoi): Builder
    {
        return DB::table('visits AS v')->join('patients AS p', 'p.id', '=', 'v.patient_id')
            ->whereIn('v.statut', ['en_attente', 'en_cours', 'termine'])
            ->when($quoi === 'sorties', fn ($q) => $q->where('v.type', 'hospitalisation'));
    }

    private function colonne(string $quoi): string
    {
        return $quoi === 'sorties' ? 'v.date_sortie' : 'v.date_entree';
    }

    private function axe(string $axe): string
    {
        if ($axe !== 'age') {
            return self::AXES[$axe];
        }
        $annees = 'EXTRACT(YEAR FROM age(v.date_entree, p.date_naissance))';

        return 'CASE WHEN p.date_naissance IS NULL THEN NULL '
            .collect(self::TRANCHES_AGE)->map(fn ($b, $t) => "WHEN {$annees} <= {$b[1]} THEN '{$t}'")->implode(' ').' END';
    }

    /** Les séjours découpés à chaque changement de service, entre deux dates. */
    private function etapes(string $du, string $au): Builder
    {
        // Terminé sans date de sortie : on retient la dernière écriture, plutôt
        // que de garder ce patient au lit pour toujours.
        $fin = "CASE WHEN v.date_sortie IS NULL AND v.statut = 'termine' THEN v.updated_at ELSE v.date_sortie END";
        $debut = 'GREATEST(v.date_entree, v.admission_demandee_le)';
        $sejours = fn () => DB::table('visits AS v')->where('v.type', 'hospitalisation')->whereIn('v.statut', ['en_attente', 'en_cours', 'termine'])
            ->whereRaw("v.date_entree < DATE '{$au}' + 1")->whereRaw("COALESCE({$fin}, 'infinity') >= DATE '{$du}'");

        $premieres = $sejours()
            ->leftJoinLateral(DB::table('transferts_service AS t')->whereColumn('t.visit_id', 'v.id')->orderBy('t.transfere_a')->limit(1)
                ->select('t.id', 't.service_source_id', 't.transfere_a'), 't1')
            ->selectRaw("v.id AS visit_id, CASE WHEN t1.id IS NULL THEN v.service_id ELSE t1.service_source_id END AS service_id, {$debut} AS debut, COALESCE(t1.transfere_a, {$fin}) AS fin");
        $suivantes = $sejours()->join('transferts_service AS t', 't.visit_id', '=', 'v.id')
            ->selectRaw("v.id AS visit_id, t.service_destination_id AS service_id, t.transfere_a AS debut, COALESCE(LEAD(t.transfere_a) OVER (PARTITION BY t.visit_id ORDER BY t.transfere_a), {$fin}) AS fin");

        return DB::query()->fromSub($premieres->unionAll($suivantes), 'x')
            ->whereRaw("x.debut < DATE '{$au}' + 1")->whereRaw("COALESCE(x.fin, 'infinity') >= DATE '{$du}'")->select('x.*');
    }

    private function baseExamens(string $domaine): Builder
    {
        return DB::table('examens_laboratoire AS e')->where('e.domaine', $domaine);
    }

    private function baseSorties(): Builder
    {
        return DB::table('mouvements_stock AS m')->where('m.type', 'like', 'sortie%');
    }

    /** @var ?Collection<string, TypeExamen> */
    private ?Collection $types = null;

    private function typesExamen(): Collection
    {
        return $this->types ??= TypeExamen::all()->keyBy('id');
    }

    private function unite(?TypeExamen $t, string $domaine): string
    {
        return $domaine === 'imagerie' ? ($t?->libelleModalite() ?? 'Autre') : ($t?->uniteAnalyse() ?? 'Autres analyses');
    }

    /** Remplace les identifiants par des noms, en une lecture par axe. */
    private function nommer(string $axe, Collection $lignes): Collection
    {
        $ids = $lignes->pluck('cle')->filter()->values()->all();
        $noms = match ($axe) {
            'service' => DB::table('services')->whereIn('id', $ids)->pluck('nom', 'id'),
            'specialite' => DB::table('types_consultation')->whereIn('id', $ids)->pluck('libelle', 'id'),
            'medecin', 'operateur' => DB::table('users')->whereIn('id', $ids)->selectRaw("id, TRIM(CONCAT_WS(' ', prenom, nom)) AS nom")->pluck('nom', 'id'),
            'officine' => DB::table('officines')->whereIn('id', $ids)->pluck('nom', 'id'),
            'medicament' => DB::table('medicaments')->whereIn('id', $ids)->selectRaw("id, TRIM(CONCAT_WS(' ', denomination_commune, dosage)) AS nom")->pluck('nom', 'id'),
            'type' => collect(self::TYPES_PASSAGE), 'sexe' => collect(self::SEXES), 'prise_en_charge' => collect(self::PRISES_EN_CHARGE),
            'jour_semaine' => collect(self::JOURS), 'issue' => collect(Visit::MODES_SORTIE), 'etape' => collect(self::ETAPES_EXAMEN),
            'delai' => collect(self::DELAIS), 'mouvement' => collect(self::MOUVEMENTS), 'urgent' => collect(['1' => 'Urgents', '0' => 'Non urgents']),
            default => collect(),
        };

        return $lignes->each(fn ($l) => $l->libelle = $l->cle === null ? 'Non précisé' : ($noms[$l->cle] ?? $l->cle));
    }

    /** Le nom d'une valeur de filtre, pour le titre d'une liste. */
    public function nomDe(string $axe, string $valeur): string
    {
        if ($axe === 'type_examen') {
            return $this->typesExamen()->get($valeur)?->libelle ?? 'examen inconnu';
        }
        if ($valeur === 'aucun') {
            return 'non précisé';
        }
        if ($axe === 'heure') {
            return "de {$valeur} h à ".((int) $valeur + 1).' h';
        }
        $uuid = in_array($axe, ['service', 'specialite', 'medecin', 'operateur'], true);

        return $uuid && ! \Illuminate\Support\Str::isUuid($valeur) ? 'inconnu'
            : $this->nommer($axe, collect([(object) ['cle' => $valeur, 'libelle' => $valeur]]))->first()->libelle;
    }
}
