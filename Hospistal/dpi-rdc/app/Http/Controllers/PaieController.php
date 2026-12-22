<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\OutilsDeGestion;
use App\Models\Agent;
use App\Models\AvanceSalaire;
use App\Models\BulletinPaie;
use App\Models\PeriodePaie;
use App\Models\RubriquePaie;
use App\Models\VariablePaie;
use App\Services\DeviseService;
use App\Services\PaieService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * La paie : préparation, contrôle par catégorie, validation, bulletins,
 * listes de paiement, déclarations, avances sur salaire.
 */
class PaieController extends Controller
{
    use OutilsDeGestion;

    public function __construct(private readonly PaieService $paie) {}

    public function index(): View
    {
        $this->autoriser('paie.preparer', 'paie.valider');
        $periodes = PeriodePaie::with(['prepareePar', 'valideePar'])->orderByDesc('mois')->paginate(24);

        return view('paie.index', [
            'periodes' => $periodes,
            'evolution' => PeriodePaie::where('statut', '<>', 'brouillon')->orderByDesc('mois')->limit(12)->get()->reverse()->values(),
            'prochain' => ($dernier = PeriodePaie::max('mois')) ? min(now()->format('Y-m'), \Illuminate\Support\Carbon::parse($dernier.'-01')->addMonth()->format('Y-m')) : now()->format('Y-m'),
            'confirmation' => $this->paie->confirmation(), 'agents' => Agent::where('statut', 'actif')->count(),
            'peutPreparer' => $this->peut('paie.preparer'),
        ]);
    }

    public function preparer(Request $request): RedirectResponse
    {
        $this->autoriser('paie.preparer');
        $d = $request->validate(['mois' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']], ['mois.regex' => 'Choisissez un mois.']);
        if ($d['mois'] > now()->format('Y-m')) {
            return back()->with('error', 'On ne prépare pas la paie d\'un mois qui n\'a pas commencé.');
        }

        try {
            $periode = $this->paie->preparer($d['mois']);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('paie.show', $periode)->with('success', "Paie de {$periode->libelleMois()} préparée : {$periode->effectif} bulletin(s) à vérifier.");
    }

    public function show(Request $request, PeriodePaie $periode): View
    {
        $this->autoriser('paie.preparer', 'paie.valider');
        $categorie = \Illuminate\Support\Str::isUuid((string) $request->query('categorie')) ? $request->query('categorie') : null;

        return view('paie.show', [
            'periode' => $periode->load(['prepareePar', 'valideePar']),
            'categories' => $this->paie->parCategorie($periode),
            'bulletins' => $periode->bulletins()->with(['agent', 'service'])->when($categorie, fn ($q) => $q->where('categorie_agent_id', $categorie))
                ->when($request->boolean('anomalies'), fn ($q) => $q->whereNotNull('anomalie'))->orderBy('numero')->paginate(50)->withQueryString(),
            'anomalies' => $periode->bulletins()->whereNotNull('anomalie')->count(),
            'depenses' => $periode->depenses()->with('compte')->where('statut', '<>', 'rejetee')->orderBy('numero')->get(),
            'variables' => VariablePaie::with(['agent', 'rubrique'])->where('mois', $periode->mois)->orderByDesc('created_at')->limit(200)->get(),
            'agents' => $periode->estModifiable() ? Agent::where('statut', 'actif')->orderBy('nom')->get(['id', 'matricule', 'nom', 'postnom', 'prenom']) : collect(),
            'rubriques' => RubriquePaie::where('est_actif', true)->orderBy('ordre')->get(),
            'confirmation' => $this->paie->confirmation(), 'categorie' => $categorie,
            'peutPreparer' => $this->peut('paie.preparer'), 'peutValider' => $this->peut('paie.valider'),
        ]);
    }

    public function recalculer(PeriodePaie $periode): RedirectResponse
    {
        $this->autoriser('paie.preparer');

        return $this->tenter(fn () => $this->paie->recalculer($periode), 'Bulletins recalculés avec les fiches, primes et absences du moment.');
    }

    public function valider(PeriodePaie $periode): RedirectResponse
    {
        $this->autoriser('paie.valider');

        return $this->tenter(fn () => $this->paie->valider($periode), 'Paie validée. Les paiements attendent en gestion financière, une ligne par catégorie.');
    }

    public function rouvrir(Request $request, PeriodePaie $periode): RedirectResponse
    {
        $this->autoriser('paie.valider');
        $d = $request->validate(['motif' => 'required|string|max:500'], ['motif.required' => 'Dites pourquoi la paie est rouverte.']);

        return $this->tenter(fn () => $this->paie->annulerValidation($periode, $d['motif']), 'Paie rouverte : corrigez, recalculez, puis faites-la valider.');
    }

    public function ajouterVariable(Request $request, PeriodePaie $periode): RedirectResponse
    {
        $this->autoriser('paie.preparer');
        $d = $request->validate([
            'agent_id' => 'required|uuid|exists:agents,id', 'rubrique_paie_id' => 'required|uuid|exists:rubriques_paie,id',
            'quantite' => 'required|numeric|min:0.01|max:1000', 'valeur' => 'nullable|numeric|min:0', 'devise' => 'required|in:CDF,USD', 'motif' => 'nullable|string|max:200',
        ]);

        return $this->tenter(function () use ($periode, $d) {
            if (! $periode->estModifiable()) {
                throw new \RuntimeException('Cette paie est validée : elle ne se modifie plus.');
            }
            VariablePaie::create([...$d, 'mois' => $periode->mois, 'saisi_par' => auth()->id()]);
            $this->paie->recalculer($periode);
        }, 'Élément du mois ajouté, bulletins recalculés.');
    }

    public function retirerVariable(PeriodePaie $periode, VariablePaie $variable): RedirectResponse
    {
        $this->autoriser('paie.preparer');
        abort_unless($variable->mois === $periode->mois, 404);

        return $this->tenter(function () use ($periode, $variable) {
            if (! $periode->estModifiable()) {
                throw new \RuntimeException('Cette paie est validée : elle ne se modifie plus.');
            }
            $variable->delete();
            $this->paie->recalculer($periode);
        }, 'Élément retiré, bulletins recalculés.');
    }

    // ── Documents ────────────────────────────────────────────────────────

    public function bulletin(BulletinPaie $bulletin): View
    {
        $this->autoriser('paie.preparer', 'paie.valider');

        return view('paie.bulletins-imprimer', ['bulletins' => collect([$bulletin->load(['lignes.rubrique', 'agent', 'periode', 'service'])]), 'periode' => $bulletin->periode]);
    }

    /** Tous les bulletins d'une catégorie, un par page. */
    public function bulletins(Request $request, PeriodePaie $periode): View
    {
        $this->autoriser('paie.preparer', 'paie.valider');

        return view('paie.bulletins-imprimer', [
            'periode' => $periode,
            'bulletins' => $periode->bulletins()->with(['lignes.rubrique', 'agent', 'service'])
                ->when(\Illuminate\Support\Str::isUuid((string) $request->query('categorie')), fn ($q) => $q->where('categorie_agent_id', $request->query('categorie')))
                ->orderBy('categorie_libelle')->orderBy('numero')->get()->each->setRelation('periode', $periode),
        ]);
    }

    /** Livre de paie : tous les agents, sous-totaux par catégorie. */
    public function livre(Request $request, PeriodePaie $periode): View|Response
    {
        $this->autoriser('paie.preparer', 'paie.valider');
        $bulletins = $periode->bulletins()->with(['agent', 'service'])->orderBy('categorie_libelle')->orderBy('numero')->get();

        if ($request->query('format') === 'csv') {
            return $this->csv("livre_paie_{$periode->mois}",
                ['Bulletin', 'Matricule', 'Agent', 'Catégorie', 'Service', 'Jours payés', 'Salaire de base', 'Brut', 'CNSS', 'IPR', 'Avances', 'Autres retenues', 'Net', 'CNSS hôpital', 'INPP', 'ONEM', 'Coût total', 'Mode de paiement'],
                $bulletins->map(fn ($b) => [$b->numero, $b->agent?->matricule, $b->agent?->nom_complet, $b->categorie_libelle, $b->service?->nom, (float) $b->jours_payes, (float) $b->salaire_base, (float) $b->brut,
                    (float) $b->cnss_agent, (float) $b->ipr, (float) $b->avances, (float) $b->autres_retenues, (float) $b->net, (float) $b->cnss_patronale, (float) $b->inpp, (float) $b->onem, $b->coutTotal(), Agent::MODES_PAIEMENT[$b->mode_paiement] ?? '']));
        }

        return view('paie.livre-imprimer', ['periode' => $periode, 'groupes' => $bulletins->groupBy(fn ($b) => $b->categorie_libelle ?? 'Sans catégorie'), 'bulletins' => $bulletins]);
    }

    /** Liste à émarger (espèces) ou ordre de virement (banque, mobile money). */
    public function paiements(Request $request, PeriodePaie $periode): View|Response
    {
        $this->autoriser('paie.preparer', 'paie.valider', 'finance.depense');
        $mode = array_key_exists((string) $request->query('mode'), Agent::MODES_PAIEMENT) ? $request->query('mode') : 'especes';
        $bulletins = $periode->bulletins()->with('agent')->where('mode_paiement', $mode)->where('net', '>', 0)
            ->when(\Illuminate\Support\Str::isUuid((string) $request->query('categorie')), fn ($q) => $q->where('categorie_agent_id', $request->query('categorie')))
            ->orderBy('categorie_libelle')->orderBy('numero')->get();

        if ($request->query('format') === 'csv') {
            return $this->csv("paiements_{$mode}_{$periode->mois}", ['Matricule', 'Bénéficiaire', 'Compte ou numéro', 'Montant (CDF)', 'Motif'],
                $bulletins->map(fn ($b) => [$b->agent?->matricule, $b->agent?->nom_complet, $b->coordonnees_paiement, (float) $b->net, 'Paie '.$periode->mois]));
        }

        return view('paie.paiements-imprimer', ['periode' => $periode, 'mode' => $mode, 'bulletins' => $bulletins]);
    }

    /** Déclarations : ce qui est dû à la CNSS, à la DGI, à l'INPP et à l'ONEM. */
    public function declarations(Request $request, PeriodePaie $periode): View|Response
    {
        $this->autoriser('paie.preparer', 'paie.valider');
        $bulletins = $periode->bulletins()->with('agent')->orderBy('numero')->get();

        if ($request->query('format') === 'csv') {
            return $this->csv("declarations_{$periode->mois}",
                ['Matricule', 'Agent', 'N° CNSS', 'Personnes à charge', 'Base CNSS', 'CNSS agent', 'CNSS hôpital', 'Base imposable', 'IPR', 'INPP', 'ONEM'],
                $bulletins->map(fn ($b) => [$b->agent?->matricule, $b->agent?->nom_complet, $b->agent?->numero_cnss, (int) $b->agent?->personnes_a_charge, (float) $b->base_cnss, (float) $b->cnss_agent, (float) $b->cnss_patronale, (float) $b->base_imposable, (float) $b->ipr, (float) $b->inpp, (float) $b->onem]));
        }

        return view('paie.declarations-imprimer', ['periode' => $periode, 'bulletins' => $bulletins]);
    }

    // ── Avances ──────────────────────────────────────────────────────────

    public function avances(Request $request): View
    {
        $this->autoriser('paie.preparer', 'paie.valider');
        $statut = array_key_exists((string) $request->query('statut'), AvanceSalaire::STATUTS) ? $request->query('statut') : null;

        return view('paie.avances', [
            'avances' => AvanceSalaire::with(['agent.categorie'])->when($statut, fn ($q) => $q->where('statut', $statut))
                ->orderByRaw("CASE statut WHEN 'demandee' THEN 0 WHEN 'approuvee' THEN 1 WHEN 'versee' THEN 2 ELSE 3 END")->orderByDesc('date_demande')->paginate(40)->withQueryString(),
            'encours' => (float) AvanceSalaire::where('statut', 'versee')->selectRaw('COALESCE(SUM(montant - rembourse), 0) AS t')->value('t'),
            'agents' => Agent::where('statut', 'actif')->orderBy('nom')->get(['id', 'matricule', 'nom', 'postnom', 'prenom']),
            'statut' => $statut, 'peutPreparer' => $this->peut('paie.preparer'), 'peutValider' => $this->peut('paie.valider'),
        ]);
    }

    public function demanderAvance(Request $request): RedirectResponse
    {
        $this->autoriser('paie.preparer');
        $d = $request->validate([
            'agent_id' => 'required|uuid|exists:agents,id', 'montant' => 'required|numeric|min:1', 'mensualites' => 'required|integer|min:1|max:24',
            'premiere_retenue' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'], 'motif' => 'nullable|string|max:1000',
        ]);

        return $this->tenter(fn () => $this->paie->demanderAvance(Agent::findOrFail($d['agent_id']), (float) $d['montant'], (int) $d['mensualites'], $d['premiere_retenue'], $d['motif'] ?? null),
            fn ($a) => "Demande {$a->numero} enregistrée : elle attend l'accord de la direction.");
    }

    public function deciderAvance(Request $request, AvanceSalaire $avance): RedirectResponse
    {
        $this->autoriser('paie.valider');
        $d = $request->validate(['decision' => 'required|in:accorder,refuser', 'reponse' => 'nullable|string|max:1000|required_if:decision,refuser'], ['reponse.required_if' => 'Un refus se motive.']);

        return $this->tenter(fn () => $this->paie->deciderAvance($avance, $d['decision'] === 'accorder', $d['reponse'] ?? null),
            $d['decision'] === 'accorder' ? 'Avance accordée : la trésorerie peut la verser.' : 'Avance refusée.');
    }

    // ── Réglages ─────────────────────────────────────────────────────────

    public function reglages(): View
    {
        $this->autoriser('paie.preparer', 'paie.valider');

        return view('paie.reglages', [
            'taux' => $this->paie->reglages(), 'confirmation' => $this->paie->confirmation(), 'peutRegler' => $this->peut('paie.valider'),
            'exemples' => collect([200000, 500000, 1000000, 3000000])->map(fn ($brut) => (object) [
                'brut' => $brut, 'cnss' => $cnss = round($brut * $this->paie->reglages()['cnss_agent'] / 100),
                'ipr' => $ipr = $this->paie->ipr($brut - $cnss, 0, $this->paie->reglages()), 'net' => $brut - $cnss - $ipr,
            ]),
            'usd' => app(DeviseService::class)->taux('USD'),
        ]);
    }

    public function enregistrerReglages(Request $request): RedirectResponse
    {
        $this->autoriser('paie.valider');
        $d = $request->validate([
            'cnss_agent' => 'required|numeric|min:0|max:50', 'cnss_patronale' => 'required|numeric|min:0|max:50',
            'inpp' => 'required|numeric|min:0|max:20', 'onem' => 'required|numeric|min:0|max:20',
            'ipr_plafond' => 'required|numeric|min:0|max:100', 'ipr_minimum' => 'required|numeric|min:0',
            'ipr_reduction' => 'required|numeric|min:0|max:20', 'ipr_max_personnes' => 'required|integer|min:0|max:30',
            'tranches' => 'required|array|min:1|max:10', 'tranches.*.jusqua' => 'nullable|numeric|min:0', 'tranches.*.taux' => 'nullable|numeric|min:0|max:100',
        ]);

        // Tranches remises dans l'ordre ; la dernière n'a pas de plafond.
        $lues = collect($d['tranches'])->filter(fn ($t) => filled($t['taux'] ?? null));
        $bornees = $lues->filter(fn ($t) => filled($t['jusqua'] ?? null))->sortBy(fn ($t) => (float) $t['jusqua'])->values();
        $libres = $lues->filter(fn ($t) => blank($t['jusqua'] ?? null))->values();
        if ($libres->count() !== 1) {
            return back()->withInput()->with('error', 'Une seule tranche de l\'IPR, la dernière, reste sans plafond.');
        }
        $tranches = $bornees->push($libres->first())->map(fn ($t) => ['jusqua' => filled($t['jusqua'] ?? null) ? (float) $t['jusqua'] : null, 'taux' => (float) $t['taux']])->all();

        $this->paie->regler([
            ...array_map('floatval', collect($d)->except(['tranches', 'ipr_max_personnes'])->all()),
            'ipr_max_personnes' => (int) $d['ipr_max_personnes'], 'ipr_tranches' => $tranches,
        ], $request->boolean('confirmer'));

        return back()->with('success', $request->boolean('confirmer') ? 'Taux enregistrés et confirmés : les paies peuvent être validées.' : 'Taux enregistrés. Il reste à les confirmer avant de valider une paie.');
    }
}
