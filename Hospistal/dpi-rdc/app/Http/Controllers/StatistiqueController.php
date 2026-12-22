<?php

namespace App\Http\Controllers;

use App\Services\PilotageService;
use App\Services\StatistiqueService;
use App\Support\Graphique;
use App\Support\PeriodeStatistique;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Statistiques de pilotage : des graphiques, la liste derrière chacun de
 * leurs chiffres, et les mêmes chiffres pour Excel.
 */
class StatistiqueController extends Controller
{
    public const ONGLETS = [
        'activite' => 'Activité', 'occupation' => 'Occupation des lits', 'labo' => 'Laboratoire',
        'imagerie' => 'Imagerie', 'pharmacie' => 'Pharmacie', 'recettes' => 'Recettes',
    ];

    public function __construct(private readonly PilotageService $pilotage, private readonly StatistiqueService $stats) {}

    public function index(Request $request): View|StreamedResponse
    {
        $onglets = $this->onglets();
        $demande = $request->query('onglet');
        abort_if($demande === 'recettes' && ! isset($onglets['recettes']), 403, 'Les recettes sont réservées à ceux qui lisent les rapports de caisse.');
        $onglet = is_string($demande) && isset($onglets[$demande]) ? $demande : 'activite';

        $periode = PeriodeStatistique::depuisRequete($request);
        $ouvrir = $this->peut('patient.view');
        $tableau = match ($onglet) {
            'occupation' => $this->pilotage->occupation($periode, $ouvrir),
            'labo', 'imagerie' => $this->pilotage->examens($onglet, $periode, $ouvrir),
            'pharmacie' => $this->pilotage->pharmacie($periode),
            'recettes' => $this->pilotage->recettes($periode, $this->peut('rapport.financier.view')),
            default => $this->pilotage->activite($periode, $ouvrir),
        };

        if ($request->query('format') === 'csv') {
            return $this->csv($onglets[$onglet], $onglet, $periode, $tableau);
        }

        return view('statistiques.index', ['onglet' => $onglet, 'onglets' => $onglets, 'p' => $periode, 'debut' => $this->manque($periode), 'alerte' => $tableau['alerte'] ?? null,
            'chiffres' => $tableau['chiffres'], 'graphiques' => $tableau['graphiques']]);
    }

    /**
     * Les dossiers derrière un chiffre. Les critères sont ceux du graphique :
     * la liste compte donc exactement ce qu'il montrait.
     */
    public function dossiers(Request $request): View
    {
        abort_unless($this->peut('patient.view'), 403);

        $quoi = in_array($request->query('quoi'), ['sorties', 'presents', 'oublies', 'labo', 'imagerie'], true) ? $request->query('quoi') : 'entrees';
        $examens = in_array($quoi, ['labo', 'imagerie'], true);
        $periode = PeriodeStatistique::depuisRequete($request);
        $filtres = collect($request->query())->only($examens ? StatistiqueService::axesExamen() : StatistiqueService::axes())
            ->filter(fn ($v) => is_string($v) && $v !== '')->map(fn ($v) => Str::limit($v, 150, ''))->all();

        $jour = is_string($j = $request->query('jour')) && preg_match('/^20\d{2}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $j) ? $j : $periode->au->toDateString();
        $q = match (true) {
            $examens => $this->stats->examens($quoi, ...[...$periode->bornes(), $filtres])->join('patients AS p', 'p.id', '=', 'e.patient_id')
                ->select('e.id', 'e.visit_id', 'e.numero_bon', 'e.date_prescription AS date', 'e.date_resultat', 'e.statut', 'e.urgence')->orderBy('e.date_prescription')->orderBy('e.id'),
            $quoi === 'presents' => $this->stats->presents($jour, $filtres['service'] ?? null),
            $quoi === 'oublies' => $this->stats->oublies(),
            default => $this->stats->passages(...[...$periode->bornes(), $filtres, $quoi]),
        };
        if (! $examens) {
            $q->leftJoin('services AS s', 's.id', '=', 'v.service_id')
                ->select('v.id', 'v.type', 'v.statut', 'v.date_entree AS date', 'v.date_sortie', 'v.mode_sortie', 's.nom AS service')
                ->orderBy($quoi === 'sorties' ? 'v.date_sortie' : 'v.date_entree')->orderBy('v.id');
        }
        $lignes = $q->addSelect('p.id AS patient_id', 'p.dossier_number', 'p.sexe', 'p.date_naissance')
            ->selectRaw("TRIM(CONCAT_WS(' ', p.nom, p.postnom, p.prenom)) AS patient")->paginate(50)->withQueryString();

        return view('statistiques.dossiers', [
            'quoi' => $quoi, 'lignes' => $lignes, 'p' => $periode, 'jour' => $jour, 'examens' => $examens,
            'criteres' => collect($filtres)->map(fn ($v, $axe) => $this->stats->nomDe($axe, $v))->values(),
            'retour' => route('statistiques.index', $periode->parametres() + ['onglet' => $examens ? $quoi : ($quoi === 'entrees' ? 'activite' : 'occupation')]),
        ]);
    }

    /** L'application n'existait pas encore : « +388 % » ne voudrait rien dire. */
    private function manque(PeriodeStatistique $p): ?string
    {
        $premier = $p->compare() ? $this->stats->premierJour() : null;
        if ($premier === null || $p->avantDu->toDateString() >= substr($premier, 0, 10)) {
            return null;
        }

        $jour = CarbonImmutable::parse($premier);

        return 'Les premiers dossiers datent du '.substr(PeriodeStatistique::enMots($jour, $jour), 3).' : '
            .($p->avantAu->toDateString() < substr($premier, 0, 10) ? 'il n\'y a rien à comparer.' : 'la période d\'avant est incomplète, ne vous fiez pas aux évolutions.');
    }

    /** Un tableau par graphique, l'un sous l'autre, comme à l'écran. */
    private function csv(string $nom, string $onglet, PeriodeStatistique $p, array $tableau): StreamedResponse
    {
        return response()->streamDownload(function () use ($nom, $p, $tableau) {
            $f = fopen('php://output', 'w');
            fwrite($f, "\xEF\xBB\xBF"); // Excel lit l'UTF-8
            // Excel en français attend une virgule décimale. Et un nom qui commence
            // par « = » y serait lu comme une formule : l'apostrophe l'en empêche.
            $ecrire = fn (array $ligne) => fputcsv($f, array_map(fn ($v) => is_float($v) || is_int($v) ? str_replace('.', ',', (string) round($v, 2)) : preg_replace('/^(?=[=+@\t-])/', "'", str_replace("\u{00A0}", ' ', (string) $v)), $ligne), ';');

            $ecrire([config('dpi.establishment_name')]);
            $ecrire(['Statistiques — '.$nom, ucfirst($p->texte()), $p->compare() ? 'comparé '.$p->contre() : '']);
            $ecrire([]);
            foreach ($tableau['chiffres'] as $c) {
                $ecrire([$c['libelle'], $c['valeur'], $c['evolution']['contre'] ?? '', $c['note'] ?? '']);
            }
            foreach ($tableau['graphiques'] as $g) {
                /** @var Graphique $g */
                $t = $g->tableau();
                $ecrire([]);
                $ecrire([$g->titre]);
                $ecrire($t['colonnes']);
                array_map($ecrire, $t['lignes']);
                if ($g->plus['note'] ?? null) {
                    $ecrire([$g->plus['note']]);
                }
            }
            fclose($f);
        }, "statistiques_{$onglet}_{$p->du->toDateString()}_{$p->au->toDateString()}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array<string, string> */
    private function onglets(): array
    {
        return array_filter(self::ONGLETS, fn ($cle) => $cle !== 'recettes' || $this->peut('rapport.financier.view') || $this->peut('finance.view') || $this->peut('compta.view'), ARRAY_FILTER_USE_KEY);
    }

    private function peut(string $droit): bool
    {
        $u = auth()->user();

        return (bool) ($u?->hasAnyRole(['super_admin', 'directeur']) || $u?->can($droit));
    }
}
