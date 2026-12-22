<?php

namespace App\Services;

use App\Models\Depense;
use App\Support\Graphique;
use App\Support\Montant;
use App\Support\PeriodeStatistique;
use Illuminate\Support\Facades\DB;

/**
 * Ce que montre chaque onglet des statistiques : quelques chiffres en tête,
 * puis les graphiques. Les calculs sont dans StatistiqueService.
 *
 * Chaque méthode rend ['chiffres' => […], 'graphiques' => […]].
 */
class PilotageService
{
    /** Les noms donnés aux modes de paiement, comme en caisse. */
    private const MODES = ['especes' => 'Espèces', 'mobile_money' => 'Mobile money', 'virement' => 'Virement', 'cheque' => 'Chèque', 'carte' => 'Carte', 'autre' => 'Autre'];

    public function __construct(
        private readonly StatistiqueService $stats, private readonly FinanceService $finances,
        private readonly ProductionService $production, private readonly CreanceService $creances,
    ) {}

    /** @param  bool  $ouvrir  peut-on ouvrir la liste des dossiers derrière un chiffre ? */
    public function activite(PeriodeStatistique $p, bool $ouvrir): array
    {
        $types = $this->stats->compter('type', $p);
        $de = fn (string $t) => $types->firstWhere('cle', $t) ?? (object) ['n' => 0, 'avant' => 0];
        $lien = fn (string $axe) => $ouvrir ? fn (string $cle) => $this->dossiers($p, [$axe => $cle]) : null;
        $total = (float) $types->sum('n');
        $sejours = $this->stats->sejours($p);

        $parType = $this->stats->serieParType($p);
        $parts = ['Consultations externes' => $parType['consultation_externe'] ?? null, 'Urgences' => $parType['urgence'] ?? null, 'Hospitalisations' => $parType['hospitalisation'] ?? null];
        $autres = array_diff_key($parType, array_flip(['consultation_externe', 'urgence', 'hospitalisation']));
        if ($autres !== []) {
            $parts['Autres'] = array_map(fn (...$v) => in_array(null, $v, true) ? null : array_sum($v), ...[...array_values($autres), array_fill(0, count($p->intervalles()), 0)]);
        }
        $parts = array_filter($parts);

        return [
            'chiffres' => [
                $this->chiffre($p, 'Admissions', $total, (float) $types->sum('avant'), lien: $ouvrir ? $this->dossiers($p) : null,
                    detail: $p->jours() > 1 ? Montant::nombre($total / $p->jours(), 1).' par jour' : null),
                $this->chiffre($p, 'Consultations externes', $de('consultation_externe')->n, $de('consultation_externe')->avant, lien: $ouvrir ? $this->dossiers($p, ['type' => 'consultation_externe']) : null),
                $this->chiffre($p, 'Urgences', $de('urgence')->n, $de('urgence')->avant, lien: $ouvrir ? $this->dossiers($p, ['type' => 'urgence']) : null),
                $this->chiffre($p, 'Hospitalisations', $de('hospitalisation')->n, $de('hospitalisation')->avant, lien: $ouvrir ? $this->dossiers($p, ['type' => 'hospitalisation']) : null),
                $this->chiffre($p, 'Durée moyenne de séjour', $sejours->duree, $p->compare() ? $this->stats->sejours($p, true)->duree : 0, 'jours', detail: $sejours->n.' sortie(s)', lien: route('statistiques.index', $p->parametres() + ['onglet' => 'occupation'])),
            ],
            'graphiques' => [
                Graphique::courbe('Admissions '.$this->parPas($p), 'Admissions', $p, $this->stats->serie($p), plus: ['large' => true, 'liens' => $this->liensDuTemps($p, $ouvrir)]),
                Graphique::colonnes('Par type de passage', $p, $parts, plus: ['liens' => $this->liensDuTemps($p, $ouvrir)]),
                // Sur un seul jour, la courbe heure par heure dit déjà tout.
                ...($p->pas === 'heure' ? [] : [$this->affluence($p, $ouvrir)]),
                Graphique::pyramide('Qui vient', $this->stats->pyramide($p), ['aide' => 'Âge à la date du passage.', 'lien' => $ouvrir ? fn ($age, $sexe) => $this->dossiers($p, ['age' => $age, 'sexe' => $sexe]) : null]),
                Graphique::barres('Par prise en charge', 'Prise en charge', $this->stats->compter('prise_en_charge', $p), $p, plus: ['lien' => $lien('prise_en_charge')]),
                Graphique::barres('Par service', 'Service', $this->stats->compter('service', $p), $p, plus: ['lien' => $lien('service')]),
                Graphique::barres('Par spécialité', 'Spécialité', $this->stats->compter('specialite', $p), $p, plus: ['lien' => $lien('specialite'), 'sans' => 'sans spécialité indiquée']),
                Graphique::barres('Par médecin', 'Médecin', $this->stats->compter('medecin', $p), $p, plus: ['lien' => $lien('medecin'), 'aide' => 'Celui qui a reçu le patient en consultation.']),
            ],
        ];
    }

    public function occupation(PeriodeStatistique $p, bool $ouvrir): array
    {
        $maintenant = $this->stats->occupationParService();
        $lits = $this->stats->litsParService();
        $places = (int) array_sum($lits);
        $noms = DB::table('services')->pluck('nom', 'id');

        $recensement = $this->stats->recensement($p->du, $p->au);
        $avant = $p->compare() ? $this->stats->recensement($p->avantDu, $p->avantAu) : null;
        $journees = (float) array_sum(array_map('array_sum', $recensement));
        $journeesAvant = $avant === null ? 0.0 : (float) array_sum(array_map('array_sum', $avant));
        $joursAvant = $avant === null ? 1 : (int) $p->avantDu->diffInDays($p->avantAu) + 1;
        $taux = fn (float $j, int $jours) => $places > 0 ? round($j / ($places * $jours) * 100, 1) : 0.0;

        $ici = $this->stats->sejours($p);
        $la = $p->compare() ? $this->stats->sejours($p, true) : (object) ['n' => 0, 'duree' => 0];
        $occupes = (int) $maintenant->sum('occupes');
        $sorties = fn (string $axe) => $ouvrir ? fn (string $cle) => $this->dossiers($p, [$axe => $cle, 'quoi' => 'sorties']) : null;

        $graphiques = [];
        if ($p->pas !== 'heure') {
            $tous = fn (array $r, bool $a) => $this->parIntervalle($p, $this->additionner($r, $a ? $joursAvant : $p->jours()), $a);
            $graphiques[] = Graphique::courbe('Patients hospitalisés chaque nuit', 'Patients', $p, [$tous($recensement, false), $avant === null ? null : $tous($avant, true)], plus: [
                'large' => true, 'repere' => ['Lits', $places], 'aide' => $p->pas === 'jour' ? 'Présents à minuit.' : 'Présents à minuit, en moyenne.',
                'liens' => $p->pas === 'jour' && $ouvrir ? array_map(fn ($i) => $this->dossiers($p, ['quoi' => 'presents', 'jour' => $i['debut']->toDateString()]), $p->intervalles()) : [],
            ]);
            $graphiques[] = $this->carteDesLits($p, $recensement, $lits, $noms, $ouvrir);
        }
        $graphiques[] = Graphique::jauges('En ce moment', 'Service', $maintenant->mapWithKeys(fn ($l) => [$l['service']->nom => [$l['occupes'], $l['lits'], route('services.show', $l['service']->id)]])->all(), 'Lits occupés', 'Lits', ['aide' => 'Les lits marqués occupés à l\'instant, quelle que soit la période choisie.']);
        $graphiques[] = Graphique::barres('Durée moyenne de séjour', 'Service', $this->stats->dureeParService($p), $p, 'jours', ['sommable' => false, 'aide' => 'Séjours terminés dans la période.', 'lien' => $sorties('service')]);
        $graphiques[] = Graphique::barres('Issue des séjours', 'Issue', $this->stats->compter('issue', $p, 'sorties'), $p, plus: ['lien' => $sorties('issue'), 'garderVide' => true]);

        $oublies = $this->stats->oublies()->count();

        return [
            'alerte' => $oublies > 0 ? [$oublies.' patient(s) notés hospitalisés depuis plus de trois mois, sans sortie. S\'ils sont partis, l\'occupation est surestimée.', $ouvrir ? route('statistiques.dossiers', ['quoi' => 'oublies']) : null] : null,
            'chiffres' => [
                ['libelle' => 'Lits occupés en ce moment', 'valeur' => $occupes.' / '.$places, 'note' => $places > 0 ? Montant::pourcent($occupes / $places * 100) : null],
                $this->chiffre($p, 'Occupation moyenne', $taux($journees, $p->jours()), $taux($journeesAvant, $joursAvant), 'pourcent', detail: 'pour '.$places.' lits'),
                $this->chiffre($p, 'Journées d\'hospitalisation', $journees, $journeesAvant),
                $this->chiffre($p, 'Séjours terminés', $ici->n, $la->n, lien: $ouvrir ? $this->dossiers($p, ['quoi' => 'sorties']) : null),
                $this->chiffre($p, 'Durée moyenne de séjour', $ici->duree, $la->duree, 'jours'),
            ],
            'graphiques' => $graphiques,
        ];
    }

    public function examens(string $domaine, PeriodeStatistique $p, bool $ouvrir): array
    {
        $labo = $domaine === 'labo';
        $ici = $this->stats->chiffresExamens($domaine, $p);
        $la = $p->compare() ? $this->stats->chiffresExamens($domaine, $p, true) : (object) ['total' => 0, 'urgents' => 0, 'valides' => 0, 'comptes_rendus' => 0, 'median' => null];
        $analyses = $this->stats->compterAnalyses($domaine, $p);
        $adresse = fn (array $f = []) => $this->dossiers($p, ['quoi' => $domaine] + $f);
        $lien = fn (string $axe) => $ouvrir ? fn (string $cle) => $adresse([$axe => $cle]) : null;
        $rendus = $labo ? 'valides' : 'comptes_rendus';
        $delais = $this->stats->compterExamens($domaine, 'delai', $p)->sortBy(fn ($l) => array_search((string) $l->cle, array_map('strval', array_keys(StatistiqueService::DELAIS)), true))->values();
        $etapes = $this->stats->compterExamens($domaine, 'etape', $p)->sortBy(fn ($l) => array_search($l->cle, array_keys(StatistiqueService::ETAPES_EXAMEN), true))->values();

        return [
            'chiffres' => [
                $this->chiffre($p, $labo ? 'Bons d\'analyse' : 'Examens prescrits', $ici->total, $la->total, lien: $ouvrir ? $adresse() : null),
                $this->chiffre($p, 'Dont urgents', $ici->urgents, $la->urgents, lien: $ouvrir ? $adresse(['urgent' => '1']) : null),
                $this->chiffre($p, $labo ? 'Résultats validés' : 'Comptes rendus signés', $ici->{$rendus}, $la->{$rendus}),
                $ici->median === null ? ['libelle' => 'Délai de rendu', 'valeur' => '—', 'note' => 'aucun résultat rendu']
                    : $this->chiffre($p, 'Délai de rendu', $ici->median, (float) $la->median, 'heures', sens: -1, detail: 'la moitié attend moins ; moyenne '.str_replace('.', ',', (string) $ici->moyen).' h'),
            ],
            'graphiques' => [
                Graphique::courbe(($labo ? 'Bons d\'analyse ' : 'Examens d\'imagerie ').$this->parPas($p), $labo ? 'Bons' : 'Examens', $p, $this->stats->serieExamens($domaine, $p),
                    plus: ['large' => true, 'liens' => $this->liensDuTemps($p, $ouvrir, ['quoi' => $domaine])]),
                Graphique::barres($labo ? 'Par unité d\'analyse' : 'Par modalité', $labo ? 'Unité' : 'Modalité', $analyses['unite'], $p, plus: ['lien' => $lien('unite')] + ['part' => false] + ($labo ? ['aide' => 'Un bon qui touche deux unités compte dans chacune.'] : [])),
                Graphique::barres('Examens les plus demandés', 'Examen', $analyses['type_examen'], $p, plus: ['lien' => $lien('type_examen'), 'part' => false]),
                Graphique::barres('Du bon au résultat', 'Délai', $delais, $p, plus: ['lien' => $lien('delai'), 'aide' => 'Temps entre la prescription et le résultat.', 'sans' => 'sans résultat pour le moment']),
                Graphique::barres('Où en sont les bons', 'Étape', $etapes, $p, plus: ['lien' => $lien('etape')]),
                Graphique::barres($labo ? 'Par laborantin' : 'Par radiologue', $labo ? 'Laborantin' : 'Radiologue', $this->stats->compterExamens($domaine, 'operateur', $p), $p, plus: ['lien' => $lien('operateur')]),
            ],
        ];
    }

    public function pharmacie(PeriodeStatistique $p): array
    {
        $produits = $this->stats->compterSorties('medicament', $p);
        $mouvements = $this->stats->compterMouvements($p);
        $de = fn (string ...$t) => $mouvements->whereIn('cle', $t);

        return [
            'chiffres' => [
                $this->chiffre($p, 'Unités sorties', $produits->sum('n'), $produits->sum('avant')),
                $this->chiffre($p, 'Dispensations', $de('sortie_dispensation')->sum('n'), $de('sortie_dispensation')->sum('avant')),
                $this->chiffre($p, 'Produits différents', $produits->where('n', '>', 0)->count(), $produits->where('avant', '>', 0)->count()),
                $this->chiffre($p, 'Destructions et pertes', $de('sortie_peremption', 'sortie_perte')->sum('n'), $de('sortie_peremption', 'sortie_perte')->sum('avant'), sens: -1, detail: 'mouvements'),
            ],
            'graphiques' => [
                Graphique::courbe('Unités sorties '.$this->parPas($p), 'Unités', $p, $this->stats->serieSorties($p), plus: ['large' => true, 'aide' => 'Comprimés, flacons et ampoules confondus. Les transferts vers une officine ne comptent pas.']),
                Graphique::barres('Produits les plus consommés', 'Produit', $produits, $p),
                Graphique::barres('Sorties par officine', 'Officine', $this->stats->compterSorties('officine', $p), $p, plus: ['sans' => 'unités sans officine indiquée']),
                Graphique::barres('Mouvements par type', 'Type', $mouvements, $p, plus: ['aide' => 'En nombre de mouvements, pas en unités.']),
            ],
        ];
    }

    /** L'argent : réservé à ceux qui lisent déjà les rapports de caisse. */
    public function recettes(PeriodeStatistique $p, bool $caisse): array
    {
        [$b, $a] = [$p->bornes(), $p->compare() ? $p->bornes(true) : null];
        $net = 'SUM('.ProductionService::NET.')';
        $encaisse = $this->stats->courbe($p, fn () => $this->finances->recettes(), 'date', 'SUM(montant_cdf)');
        $facture = $this->stats->courbe($p, fn () => $this->production->factureNet(), 'f.date_facture', $net);
        // La courbe de la veille va jusqu'au soir ; son total s'arrête à la même heure.
        $avant = fn (?array $serie, callable $requete, string $date, string $mesure) => match (true) {
            $serie === null => 0.0, $p->memeHeure() => (float) $requete()->whereBetween($date, $a)->selectRaw("{$mesure} AS n")->value('n'), default => (float) array_sum($serie),
        };
        $depenses = fn (?array $x) => $x === null ? 0.0 : (float) Depense::where('statut', 'payee')->whereBetween('payee_at', $x)->sum('montant_cdf');

        $par = function (string $colonne) use ($p) {
            $lire = fn (bool $avant) => $this->finances->recettes()->whereBetween('date', $p->bornes($avant))->selectRaw("{$colonne} AS cle, SUM(montant_cdf) AS n")->groupBy('cle')->pluck('n', 'cle');

            return $this->rapprocher($lire(false), $p->compare() ? $lire(true) : collect());
        };
        $services = fn (bool $avant) => $this->production->par('service', ...$p->bornes($avant))->pluck('net', 'libelle');
        $jours = $p->pas === 'jour' && $caisse ? array_map(fn ($i) => route('rapports.caisse.jour', $i['debut']->toDateString()), $p->intervalles()) : [];

        return [
            'chiffres' => [
                $this->chiffre($p, 'Encaissé', array_sum($encaisse[0]), $avant($encaisse[1], fn () => $this->finances->recettes(), 'date', 'SUM(montant_cdf)'), 'fc', sens: 1, detail: 'guichet, acomptes, assurances'),
                $this->chiffre($p, 'Facturé', array_sum($facture[0]), $avant($facture[1], fn () => $this->production->factureNet(), 'f.date_facture', $net), 'fc', detail: 'net des avoirs et remises'),
                // Sans jugement : les factures d'avant ont eu plus de temps pour se payer.
                $this->chiffre($p, 'Reste dû par les patients', $this->creances->resteDu(...$b), $a ? $this->creances->resteDu(...$a) : 0, 'fc', detail: 'sur les factures de la période'),
                $this->chiffre($p, 'Dépenses payées', $depenses($b), $depenses($a), 'fc'),
            ],
            'graphiques' => [
                Graphique::courbe('Argent encaissé '.$this->parPas($p), 'Encaissé', $p, $encaisse, 'fc', ['large' => true, 'liens' => $jours, 'action' => 'Voir la caisse du jour']),
                Graphique::courbes('Facturé et encaissé', $p, ['Encaissé' => $encaisse[0], 'Facturé' => $facture[0]], 'fc', ['aide' => 'L\'écart est ce qui reste à recouvrer, auprès des patients et des assurances.', 'liens' => $jours, 'action' => 'Voir la caisse du jour']),
                Graphique::barres('Facturé par service', 'Service', $this->rapprocher($services(false), $p->compare() ? $services(true) : collect()), $p, 'fc'),
                Graphique::barres('Encaissé par mode de paiement', 'Mode', $par('mode')->each(fn ($l) => $l->libelle = self::MODES[$l->cle] ?? ucfirst(str_replace('_', ' ', $l->cle))), $p, 'fc'),
                Graphique::barres('D\'où vient l\'argent', 'Origine', $par('nature')->each(fn ($l) => $l->libelle = FinanceService::NATURES_RECETTE[$l->cle] ?? $l->cle), $p, 'fc'),
            ],
        ];
    }

    // ── Les deux grilles ────────────────────────────────────────────────

    private function affluence(PeriodeStatistique $p, bool $ouvrir): Graphique
    {
        $a = $this->stats->affluence($p);
        $jours = array_filter(StatistiqueService::JOURS, fn ($j) => $a['jours'][$j] > 0, ARRAY_FILTER_USE_KEY);
        $arrivees = fn (float $m) => str_replace('.', ',', (string) round($m, 1)).' arrivée'.($m >= 2 ? 's' : '').' en moyenne';
        [$pic, $jourPic, $heurePic] = [0.0, null, 0];
        foreach ($jours as $j => $nom) {
            foreach ($a['moyennes'][$j] as $h => $m) {
                if ($m > $pic) {
                    [$pic, $jourPic, $heurePic] = [$m, $nom, $h];
                }
            }
        }

        return Graphique::carte('Heures d\'affluence', 'Jour', array_map(fn ($h) => (string) $h, range(0, 23)),
            collect($jours)->mapWithKeys(fn ($nom, $j) => [$nom => $a['moyennes'][$j]])->all(), 'moyenne', [
                'colonnesLongues' => array_map(fn ($h) => "{$h} h à ".($h + 1).' h', range(0, 23)), 'uniteColonnes' => ' h',
                'aide' => 'Arrivées par heure, en moyenne'.($p->jours() > 7 ? ' sur les mêmes jours de la semaine.' : '.'),
                'note' => $jourPic ? "Le plus chargé : le ".mb_strtolower($jourPic)." de {$heurePic} h à ".($heurePic + 1).' h, '.$arrivees($pic).'.' : null,
                'bulles' => array_map(fn ($j) => array_map(fn ($h) => array_values(array_filter([
                    ['', ...explode(' ', $arrivees($a['moyennes'][$j][$h]), 2)],
                    $a['jours'][$j] > 1 ? ['', (string) $a['totaux'][$j][$h], 'sur '.$a['jours'][$j].' jours'] : null,
                ])), range(0, 23)), array_keys($jours)),
                'liens' => $ouvrir ? array_map(fn ($j) => array_map(fn ($h) => $a['totaux'][$j][$h] > 0 ? $this->dossiers($p, ['jour_semaine' => $j, 'heure' => $h]) : null, range(0, 23)), array_keys($jours)) : [],
            ]);
    }

    private function carteDesLits(PeriodeStatistique $p, array $recensement, array $lits, $noms, bool $ouvrir): Graphique
    {
        $points = $p->intervalles();
        [$lignes, $bulles, $liens] = [[], [], []];
        foreach (collect($lits)->sortBy(fn ($n, $id) => $noms[$id] ?? '') as $id => $places) {
            $patients = $this->parIntervalle($p, $recensement[$id] ?? array_fill(0, $p->jours(), 0), false);
            $lignes[$noms[$id] ?? 'Service retiré'] = array_map(fn ($n) => round($n / $places * 100, 1), $patients);
            $bulles[] = array_map(fn ($n) => [['', Montant::pourcent($n / $places * 100), 'occupé'], ['', str_replace('.', ',', (string) round($n, 1)), "patient(s) pour {$places} lits"]], $patients);
            $liens[] = $p->pas === 'jour' && $ouvrir ? array_map(fn ($i, $n) => $n > 0 ? $this->dossiers($p, ['quoi' => 'presents', 'jour' => $i['debut']->toDateString(), 'service' => $id]) : null, $points, $patients) : [];
        }
        $ailleurs = array_sum(array_map('array_sum', array_diff_key($recensement, $lits)));

        return Graphique::carte('Occupation par service', 'Service', array_column($points, 'court'), $lignes, 'pourcent', [
            'colonnesLongues' => array_column($points, 'long'), 'paliers' => [25, 50, 75, 100], 'large' => true, 'bulles' => $bulles, 'liens' => $liens,
            'legende' => ['vide', 'moins de 25 %', '25 à 50 %', '50 à 75 %', '75 à 100 %', 'complet ou au-delà'],
            'aide' => 'Patients présents à minuit, rapportés aux lits d\'aujourd\'hui. Les transferts d\'un service à l\'autre sont suivis.',
            'note' => $ailleurs > 0 ? Montant::nombre($ailleurs).' journée(s) dans un service sans lit enregistré.' : null,
        ]);
    }

    // ── Outils ──────────────────────────────────────────────────────────

    /** Un chiffre de tête et son évolution. $sens : 1 si monter est bon, -1 si c'est mauvais, 0 si on ne juge pas. */
    private function chiffre(PeriodeStatistique $p, string $libelle, float $n, float $avant, string $unite = 'nombre', int $sens = 0, ?string $detail = null, ?string $lien = null): array
    {
        $ecrire = fn (float $v) => match ($unite) {
            'fc' => Montant::fc($v), 'pourcent' => Montant::pourcent($v), 'jours' => str_replace('.', ',', (string) round($v, 1)).' j',
            'heures' => str_replace('.', ',', (string) round($v, 1)).' h', default => Montant::nombre($v),
        };
        $evolution = null;
        if ($p->compare()) {
            $ecart = round($n - $avant, 2);
            $fleche = $ecart > 0 ? '↑' : ($ecart < 0 ? '↓' : '=');
            $combien = match (true) {
                $ecart == 0.0 => '', $unite === 'pourcent' => ' '.str_replace('.', ',', (string) round(abs($ecart), 1)).' point(s)',
                // Passer de 2 à 6 n'est pas « + 200 % » : sur peu, on dit l'écart.
                $avant < 10 || $unite === 'jours' || $unite === 'heures' => ' '.$ecrire(abs($ecart)),
                default => ' '.Montant::pourcent(abs($ecart) / $avant * 100),
            };
            $evolution = ['texte' => trim($fleche.$combien), 'contre' => 'contre '.$ecrire($avant), 'ton' => $sens === 0 || $ecart == 0.0 ? '' : ($ecart * $sens > 0 ? 'bon' : 'alerte')];
        }

        return ['libelle' => $libelle, 'valeur' => $ecrire($n), 'note' => $detail, 'evolution' => $evolution, 'lien' => $lien];
    }

    private function dossiers(PeriodeStatistique $p, array $filtres = []): string
    {
        return route('statistiques.dossiers', $filtres + ['debut' => $p->du->toDateString(), 'fin' => $p->au->toDateString()]);
    }

    /** Un lien par point de la courbe. */
    private function liensDuTemps(PeriodeStatistique $p, bool $ouvrir, array $filtres = []): array
    {
        return ! $ouvrir ? [] : array_map(fn ($i, $h) => route('statistiques.dossiers', $filtres + ['debut' => $i['debut']->toDateString(), 'fin' => $i['fin']->toDateString()]
            // Les examens n'ont pas d'axe horaire : le lien ouvre la journée.
            + ($p->pas === 'heure' && $filtres === [] ? ['heure' => $h] : [])), $p->intervalles(), array_keys($p->intervalles()));
    }

    private function parPas(PeriodeStatistique $p): string
    {
        return ['heure' => 'heure par heure', 'jour' => 'par jour', 'semaine' => 'par semaine', 'mois' => 'par mois'][$p->pas];
    }

    /** @param array<string, list<int>> $recensement */
    private function additionner(array $recensement, int $jours): array
    {
        return array_map(fn ($i) => array_sum(array_column($recensement, $i)), range(0, $jours - 1));
    }

    /** Des valeurs quotidiennes ramenées au pas de la courbe, en moyenne. @return list<float> */
    private function parIntervalle(PeriodeStatistique $p, array $parJour, bool $avant): array
    {
        $debut = $avant ? $p->avantDu : $p->du;

        return array_map(function ($i) use ($debut, $parJour) {
            $morceau = array_slice($parJour, (int) $debut->diffInDays($i['debut']), (int) $i['debut']->diffInDays($i['fin']) + 1);

            return $morceau === [] ? 0.0 : round(array_sum($morceau) / count($morceau), 1);
        }, $p->intervalles($avant));
    }

    /** Deux lectures nom => valeur, mises face à face. */
    private function rapprocher($ici, $la)
    {
        return $ici->keys()->merge($la->keys())->unique()
            ->map(fn ($k) => (object) ['cle' => (string) $k, 'libelle' => (string) $k, 'n' => (float) ($ici[$k] ?? 0), 'avant' => (float) ($la[$k] ?? 0)])
            ->sortByDesc('n')->values();
    }
}
