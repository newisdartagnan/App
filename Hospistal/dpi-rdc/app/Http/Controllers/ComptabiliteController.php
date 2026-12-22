<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\OutilsDeGestion;
use App\Models\Assurance;
use App\Models\ClotureFinanciere;
use App\Models\CompteComptable;
use App\Models\CompteTresorerie;
use App\Models\Depense;
use App\Models\Ecriture;
use App\Models\EngagementPaiement;
use App\Models\Equipement;
use App\Models\FactureConvention;
use App\Models\Fournisseur;
use App\Models\Immobilisation;
use App\Models\Patient;
use App\Models\PeriodePaie;
use App\Models\ReglementConvention;
use App\Models\Service;
use App\Services\ComptabiliteService;
use App\Services\CreanceService;
use App\Services\FinanceService;
use App\Services\ParametreService;
use App\Services\PersonnelService;
use App\Services\ProductionService;
use App\Services\RecouvrementService;
use App\Support\PlanComptable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Comptabilité : la production et qui la doit, les créances échues, les
 * fournisseurs, et les livres comptables.
 */
class ComptabiliteController extends Controller
{
    use OutilsDeGestion;

    public function __construct(
        private readonly ProductionService $production,
        private readonly CreanceService $creances,
        private readonly ComptabiliteService $comptabilite,
        private readonly FinanceService $finance,
    ) {}

    // ── Vue d'ensemble ───────────────────────────────────────────────────

    public function tableau(Request $request): View
    {
        $this->autoriser('compta.view', 'rapport.financier.view');
        $mois = Carbon::createFromFormat('!Y-m-d', $this->moisDemande($request).'-01');
        [$du, $au] = [$mois->toDateString(), $mois->copy()->endOfMonth()->toDateString()];
        $livres = $this->peut('compta.view');

        return view('compta.tableau', [
            'mois' => $mois,
            'livres' => $livres,
            'production' => $this->production->totaux($du, $au),
            // Un mois en cours se compare aux mêmes jours du mois d'avant.
            'precedent' => $this->production->totaux($mois->copy()->subMonth()->toDateString(),
                ($mois->isCurrentMonth() ? now()->subMonthNoOverflow() : $mois->copy()->subMonth()->endOfMonth())->toDateString()),
            'tendance' => $this->production->tendance($mois->copy()->endOfMonth()),
            'services' => $this->production->par('service', $du, $au)->take(8),
            'resultat' => $this->finance->resultat($du, $au),
            'creances' => $this->creances->synthese(),
            'fournisseurs' => $this->finance->dettesFournisseurs(),
            'tresorerie' => $livres ? CompteTresorerie::where('est_actif', true)->orderBy('type')->get()->map(fn ($c) => (object) ['compte' => $c, 'solde' => $this->finance->solde($c)]) : collect(),
            'budget' => $this->finance->budget($mois->year)->filter(fn ($b) => in_array($b->etat, ['depasse', 'trop_vite', 'non_budgete'], true)),
            'paie' => $livres ? PeriodePaie::where('mois', $mois->format('Y-m'))->first() : null,
            'alertes' => $this->alertes($livres),
        ]);
    }

    /** @return array<int, array{0: string, 1: ?string}> message, lien */
    private function alertes(bool $livres): array
    {
        $alertes = [];
        $retard = Depense::where('statut', 'en_attente')->where('date_depense', '<', today()->subDays(7))->count();
        if ($retard) {
            $alertes[] = ["{$retard} dépense(s) attendent une décision depuis plus d'une semaine.", route('finance.depenses', ['statut' => 'en_attente', 'du' => now()->subYear()->toDateString()])];
        }
        $moisPasse = now()->startOfMonth()->subMonth();
        if ($livres && ! ClotureFinanciere::estClos($moisPasse) && now()->day > 10) {
            $alertes[] = ['Le mois de '.$moisPasse->locale('fr')->translatedFormat('F Y').' n\'est pas encore clôturé.', route('finance.resultat')];
        }
        if ($this->peut('personnel.manage')) {
            $contrats = app(PersonnelService::class)->contratsAFinir()->count();
            if ($contrats) {
                $alertes[] = ["{$contrats} contrat(s) d'agents arrivent à terme.", route('personnel.index', ['vue' => 'contrats'])];
            }
        }

        return $alertes;
    }

    // ── Production ───────────────────────────────────────────────────────

    public function production(Request $request): View|Response
    {
        $this->autoriser('compta.view', 'rapport.financier.view');
        [$du, $au] = $this->periode($request);
        $axe = array_key_exists((string) $request->query('axe'), ProductionService::AXES) ? $request->query('axe') : 'service';
        $acte = array_key_exists((string) $request->query('acte'), ProductionService::ACTES) ? $request->query('acte') : null;
        $lignes = $this->production->par($axe, $du, $au, $acte);

        if ($request->query('format') === 'csv') {
            return $this->csv("production_{$axe}_{$du}_{$au}",
                [ProductionService::AXES[$axe], 'Actes', 'Brut', 'Avoirs', 'Net', 'Part assurances', 'Ticket modérateur', 'Patients payants', '% du total'],
                $lignes->map(fn ($l) => [$l->libelle, $l->actes, $l->brut, $l->avoirs, $l->net, $l->assurance, $l->ticket, $l->payant, $l->part]));
        }

        return view('compta.production', [
            'du' => $du, 'au' => $au, 'axe' => $axe, 'acte' => $acte, 'lignes' => $lignes,
            'totaux' => $this->production->totaux($du, $au),
            'encaisse' => $this->finance->resultat($du, $au),
        ]);
    }

    // ── Créances ─────────────────────────────────────────────────────────

    public function creances(Request $request): View
    {
        $this->autoriser('compta.view', 'rapport.financier.view');

        return view('compta.creances', [
            'synthese' => $this->creances->synthese(),
            'assurances' => $this->creances->assurances(),
            'tranches' => RecouvrementService::TRANCHES,
            'provisions' => $this->creances->tauxProvision(),
            'delai' => $this->creances->delaiPatient(),
            'peutRegler' => $this->peut('compta.ecrire'),
        ]);
    }

    public function creancesPatients(Request $request): View|Response
    {
        $this->autoriser('compta.view', 'rapport.financier.view');
        $filtres = [
            'nature' => in_array($request->query('nature'), ['ticket', 'payant'], true) ? $request->query('nature') : null,
            'tranche' => (string) $request->query('tranche'),
            'recherche' => (string) $request->query('recherche'),
        ];

        if ($request->query('format') === 'csv') {
            return $this->csv('dettes_patients_'.now()->format('Y-m-d'),
                ['Dossier', 'Patient', 'Téléphone', 'Factures', 'Plus ancienne', 'Retard (jours)', 'Ticket modérateur', 'Patient payant', 'Total dû', 'Dont échu'],
                $this->creances->patientsTous($filtres)->map(fn ($l) => [$l->patient?->dossier_number, $l->patient?->nom_complet, $l->patient?->telephone, (int) $l->factures,
                    Carbon::parse($l->plus_ancienne)->format('d/m/Y'), (int) $l->retard, (float) $l->ticket, (float) $l->payant, (float) $l->total, (float) $l->echu]));
        }

        return view('compta.creances-patients', ['lignes' => $this->creances->patients($filtres), 'filtres' => $filtres, 'tranches' => RecouvrementService::TRANCHES]);
    }

    public function creancePatient(Patient $patient): View
    {
        $this->autoriser('compta.view', 'rapport.financier.view');

        return view('compta.creance-patient', [
            'patient' => $patient,
            'factures' => $this->creances->facturesDuPatient($patient),
            'engagements' => $this->creances->suivre(EngagementPaiement::where('patient_id', $patient->id)->orderByDesc('created_at')->get()),
        ]);
    }

    public function engager(Request $request, Patient $patient): RedirectResponse
    {
        $this->autoriser('facture.annuler', 'compta.ecrire');
        $d = $request->validate([
            'montant' => 'required|numeric|min:1',
            'premiere' => 'required|date|after_or_equal:today',
            'nombre' => 'required|integer|min:1|max:24',
            'garant_nom' => 'nullable|string|max:200', 'garant_telephone' => 'nullable|string|max:40', 'observations' => 'nullable|string|max:1000',
        ], ['premiere.after_or_equal' => 'La première échéance ne peut être passée.']);

        return $this->tenter(fn () => $this->creances->engager($patient, (float) $d['montant'], Carbon::parse($d['premiere']), (int) $d['nombre'], $d),
            fn ($e) => "Engagement {$e->numero} enregistré : imprimez-le pour la signature du patient.");
    }

    public function engagement(EngagementPaiement $engagement): View
    {
        $this->autoriser('compta.view', 'rapport.financier.view', 'facture.annuler');
        $engagement->load('patient');

        return view('compta.engagement-imprimer', ['engagement' => $this->creances->suivre(collect([$engagement]))->first()]);
    }

    public function annulerEngagement(EngagementPaiement $engagement): RedirectResponse
    {
        $this->autoriser('facture.annuler', 'compta.ecrire');
        $engagement->update(['statut' => 'annule']);

        return back()->with('success', "Engagement {$engagement->numero} annulé. La dette, elle, reste due.");
    }

    /** Relevé de compte d'une assurance : bordereaux, règlements, reste. */
    public function creanceAssurance(Request $request, Assurance $assurance): View
    {
        $this->autoriser('compta.view', 'rapport.financier.view');
        $bordereaux = FactureConvention::with('assurance')->where('assurance_id', $assurance->id)->where('statut', '<>', 'annulee')
            ->orderByDesc('created_at')->limit(100)->get();

        return view($request->boolean('imprimer') ? 'compta.releve-assurance-imprimer' : 'compta.creance-assurance', [
            'assurance' => $assurance,
            'ligne' => $this->creances->assurances()->firstWhere('assurance.id', $assurance->id),
            'bordereaux' => $bordereaux,
            'reglements' => ReglementConvention::with('factureConvention')->whereIn('facture_convention_id', $bordereaux->pluck('id'))->orderByDesc('date_reglement')->limit(100)->get(),
            'nonFacture' => $this->creances->partsNonFacturees($assurance->id)->first(),
        ]);
    }

    public function reglerCreances(Request $request): RedirectResponse
    {
        $this->autoriser('compta.ecrire');
        $d = $request->validate([
            'delai' => 'required|integer|min:0|max:180',
            'provisions' => 'required|array', 'provisions.*' => 'required|numeric|min:0|max:100',
        ]);
        app(ParametreService::class)->ecrire('compta_delai_patient', (int) $d['delai']);
        app(ParametreService::class)->ecrire('compta_provisions', array_map('floatval', array_intersect_key($d['provisions'], CreanceService::PROVISIONS)));

        return back()->with('success', 'Règles des créances enregistrées.');
    }

    // ── Fournisseurs ─────────────────────────────────────────────────────

    public function fournisseurs(): View
    {
        $this->autoriser('compta.view', 'finance.view');
        $dettes = $this->finance->dettesFournisseurs();

        return view('compta.fournisseurs', [
            'dettes' => $dettes->sortByDesc('retard')->values(),
            'parFournisseur' => $dettes->groupBy(fn ($d) => $d->fournisseur?->id)->map(fn ($g) => (object) [
                'fournisseur' => $g->first()->fournisseur, 'nombre' => $g->count(), 'total' => $g->sum('reste_cdf'),
                'echu' => $g->where('retard', '>', 0)->sum('reste_cdf'), 'tranches' => $g->groupBy('tranche')->map(fn ($t) => $t->sum('reste_cdf')),
            ])->sortByDesc('total')->values(),
            'tranches' => RecouvrementService::TRANCHES,
            'fournisseurs' => $this->peut('compta.ecrire') ? Fournisseur::where('est_actif', true)->orderBy('nom')->get() : collect(),
        ]);
    }

    public function delaiFournisseur(Request $request, Fournisseur $fournisseur): RedirectResponse
    {
        $this->autoriser('compta.ecrire');
        $fournisseur->update($request->validate(['delai_paiement_jours' => 'required|integer|min:0|max:365']));

        return back()->with('success', "Délai de paiement de {$fournisseur->nom} : {$fournisseur->delai_paiement_jours} jours.");
    }

    // ── Livres ───────────────────────────────────────────────────────────

    public function comptabiliser(): RedirectResponse
    {
        $this->autoriser('compta.ecrire');
        $bilan = $this->comptabilite->comptabiliser();

        return back()->with('success', "Livres à jour : {$bilan['ecritures']} écritures tirées des pièces des mois ouverts.");
    }

    public function journal(Request $request): View|Response
    {
        $this->autoriser('compta.view');
        [$du, $au] = $this->periode($request);
        $journal = isset(PlanComptable::JOURNAUX[$request->query('journal')]) ? $request->query('journal') : null;
        $requete = Ecriture::with('lignes.compteComptable')->whereBetween('date_ecriture', [$du, $au])
            ->when($journal, fn ($q) => $q->where('journal', $journal))
            ->when($request->query('statut') === 'brouillon', fn ($q) => $q->where('est_automatique', false)->where('statut', 'brouillon'))
            ->orderBy('date_ecriture')->orderBy('numero');

        if ($request->query('format') === 'csv') {
            // Lu par paquets : un exercice entier compte des milliers d'écritures.
            return $this->csv("journal_{$du}_{$au}", ['Journal', 'N° écriture', 'Date', 'Pièce', 'Libellé', 'Compte', 'Intitulé', 'Débit', 'Crédit', 'État'], (function () use ($requete) {
                foreach ($requete->lazy(500) as $e) {
                    foreach ($e->lignes as $l) {
                        yield [$e->journal, $e->numero, $e->date_ecriture->format('d/m/Y'), $e->piece, $l->libelle ?: $e->libelle, $l->compte, $l->compteComptable?->libelle,
                            (float) $l->debit, (float) $l->credit, $e->statut === 'validee' ? 'Définitive' : ($e->est_automatique ? 'Provisoire' : 'Brouillon')];
                    }
                }
            })());
        }

        return view('compta.journal', [
            'du' => $du, 'au' => $au, 'journal' => $journal, 'ecritures' => $requete->paginate(25)->withQueryString(),
            'derniere' => $this->comptabilite->derniereMiseAJour(), 'peutEcrire' => $this->peut('compta.ecrire'),
        ]);
    }

    public function creerEcriture(?Ecriture $ecriture = null): View
    {
        $this->autoriser('compta.ecrire');
        abort_if($ecriture?->exists && ($ecriture->est_automatique || $ecriture->statut === 'validee'), 403, 'Cette écriture ne se modifie plus.');

        return view('compta.ecriture-form', [
            'ecriture' => $ecriture?->exists ? $ecriture->load('lignes') : null,
            'comptes' => CompteComptable::where('est_actif', true)->orderBy('numero')->get(['numero', 'libelle']),
        ]);
    }

    public function enregistrerEcriture(Request $request, ?Ecriture $ecriture = null): RedirectResponse
    {
        $this->autoriser('compta.ecrire');
        abort_if($ecriture?->exists && $ecriture->est_automatique, 403);
        $d = $request->validate([
            'date_ecriture' => 'required|date|before_or_equal:today',
            'journal' => ['required', Rule::in(['OD', 'AN', 'AC', 'TR'])],
            'libelle' => 'required|string|max:255', 'piece' => 'nullable|string|max:100',
            'lignes' => 'required|array|max:60',
            'lignes.*.compte' => 'nullable|string|exists:comptes_comptables,numero',
            'lignes.*.libelle' => 'nullable|string|max:255',
            'lignes.*.debit' => 'nullable|numeric|min:0', 'lignes.*.credit' => 'nullable|numeric|min:0',
        ], ['lignes.*.compte.exists' => 'Ce numéro n\'est pas au plan de comptes.']);

        return $this->tenter(
            fn () => $this->comptabilite->saisir(Carbon::parse($d['date_ecriture'])->toDateString(), $d['journal'], $d['libelle'], $d['piece'] ?? null, $d['lignes'], $ecriture?->exists ? $ecriture : null),
            fn ($e) => "Écriture {$e->numero} enregistrée en brouillon : elle comptera une fois validée.",
            route('compta.journal', ['du' => Carbon::parse($d['date_ecriture'])->startOfMonth()->toDateString(), 'au' => today()->toDateString(), 'statut' => 'brouillon'])
        );
    }

    public function voirEcriture(Ecriture $ecriture): View
    {
        $this->autoriser('compta.view');

        return view('compta.ecriture', [
            'ecriture' => $ecriture->load(['lignes.compteComptable', 'saisiePar', 'valideePar', 'extourneDe']),
            'extournee' => Ecriture::where('extourne_id', $ecriture->id)->first(),
            'peutEcrire' => $this->peut('compta.ecrire'),
        ]);
    }

    public function validerEcriture(Ecriture $ecriture): RedirectResponse
    {
        $this->autoriser('compta.ecrire');

        return $this->tenter(fn () => $this->comptabilite->valider($ecriture), "Écriture {$ecriture->numero} validée.");
    }

    public function extournerEcriture(Ecriture $ecriture): RedirectResponse
    {
        $this->autoriser('compta.ecrire');

        return $this->tenter(fn () => $this->comptabilite->extourner($ecriture), fn ($e) => "Écriture {$ecriture->numero} extournée par {$e->numero}.");
    }

    public function supprimerEcriture(Ecriture $ecriture): RedirectResponse
    {
        $this->autoriser('compta.ecrire');
        abort_if($ecriture->est_automatique, 403);

        return $this->tenter(fn () => $ecriture->delete(), "Brouillon {$ecriture->numero} supprimé.", route('compta.journal'));
    }

    public function balance(Request $request): View|Response
    {
        $this->autoriser('compta.view');
        [$du, $au] = $this->periode($request, now()->startOfYear()->toDateString());
        $comptes = $this->comptabilite->balance($du, $au);

        if ($request->query('format') === 'csv') {
            return $this->csv("balance_{$du}_{$au}", ['Compte', 'Intitulé', 'Solde de départ', 'Débit', 'Crédit', 'Solde débiteur', 'Solde créditeur'],
                $comptes->map(fn ($c) => [$c->compte, $c->libelle, $c->ouverture, $c->debit, $c->credit, $c->solde_debiteur, $c->solde_crediteur]));
        }

        return view('compta.balance', ['du' => $du, 'au' => $au, 'comptes' => $comptes, 'provisoire' => $this->comptabilite->estProvisoire($au), 'derniere' => $this->comptabilite->derniereMiseAJour()]);
    }

    public function grandLivre(Request $request): View|Response
    {
        $this->autoriser('compta.view');
        [$du, $au] = $this->periode($request, now()->startOfYear()->toDateString());
        $comptes = CompteComptable::orderBy('numero')->get(['numero', 'libelle']);
        $compte = $comptes->firstWhere('numero', $request->query('compte')) ?? $comptes->firstWhere('numero', $this->comptabilite->correspondances()['ticket_moderateur']) ?? $comptes->first();
        $csv = $request->query('format') === 'csv';
        $livre = $this->comptabilite->grandLivre($compte->numero, $du, $au, $csv ? 100000 : 100);

        if ($csv) {
            return $this->csv("grand_livre_{$compte->numero}_{$du}_{$au}", ['Date', 'Journal', 'N° écriture', 'Pièce', 'Libellé', 'Débit', 'Crédit', 'Solde'],
                collect([['', '', '', '', 'Solde de départ', '', '', $livre['ouverture']]])
                    ->concat(collect($livre['mouvements']->items())->map(fn ($m) => [Carbon::parse($m->date_ecriture)->format('d/m/Y'), $m->journal, $m->numero, $m->piece, $m->libelle ?: $m->entete, (float) $m->debit, (float) $m->credit, $m->solde])));
        }

        return view('compta.grand-livre', ['du' => $du, 'au' => $au, 'compte' => $compte, 'comptes' => $comptes, 'livre' => $livre, 'tiers' => $this->nomsTiers($livre['mouvements']->items())]);
    }

    /** @return array<string, string> */
    private function nomsTiers(array $mouvements): array
    {
        $parType = collect($mouvements)->whereNotNull('tiers_id')->groupBy('tiers_type')->map(fn ($g) => $g->pluck('tiers_id')->unique());

        return collect([
            'assurance' => Assurance::class, 'fournisseur' => Fournisseur::class, 'tresorerie' => CompteTresorerie::class,
        ])->flatMap(fn ($modele, $type) => $parType->has($type) ? $modele::whereIn('id', $parType[$type])->pluck('nom', 'id') : [])->all();
    }

    public function etats(Request $request): View
    {
        $this->autoriser('compta.view');
        [$du, $au] = $this->periode($request, now()->startOfYear()->toDateString());

        return view($request->boolean('imprimer') ? 'compta.etats-imprimer' : 'compta.etats', [
            'du' => $du, 'au' => $au, 'etats' => $this->comptabilite->etats($du, $au), 'provisoire' => $this->comptabilite->estProvisoire($au),
        ]);
    }

    public function controles(): View
    {
        $this->autoriser('compta.view');

        return view('compta.controles', ['controles' => $this->comptabilite->controles(), 'derniere' => $this->comptabilite->derniereMiseAJour(), 'peutEcrire' => $this->peut('compta.ecrire')]);
    }

    public function plan(): View
    {
        $this->autoriser('compta.view');

        return view('compta.plan', [
            'comptes' => CompteComptable::orderBy('numero')->get()->groupBy(fn ($c) => $c->classe()),
            'correspondances' => $this->comptabilite->correspondances(),
            'peutEcrire' => $this->peut('compta.ecrire'),
        ]);
    }

    public function enregistrerCompte(Request $request): RedirectResponse
    {
        $this->autoriser('compta.ecrire');
        $d = $request->validate(['numero' => ['required', 'regex:/^[1-8]\d{1,11}$/'], 'libelle' => 'required|string|max:200'],
            ['numero.regex' => 'Un numéro de compte commence par sa classe (1 à 8) et ne contient que des chiffres.']);
        $compte = CompteComptable::updateOrCreate(['numero' => $d['numero']], ['libelle' => $d['libelle'], 'est_actif' => true]);

        return back()->with('success', "Compte {$compte->numero} — {$compte->libelle} enregistré.");
    }

    public function enregistrerCorrespondances(Request $request): RedirectResponse
    {
        $this->autoriser('compta.ecrire');
        $d = $request->validate(['flux' => 'required|array', 'flux.*' => 'nullable|string|exists:comptes_comptables,numero'],
            ['flux.*.exists' => 'Un des comptes choisis n\'est pas au plan de comptes.']);
        $this->comptabilite->regler(array_intersect_key($d['flux'], PlanComptable::FLUX));

        return back()->with('success', 'Correspondances enregistrées. Mettez les livres à jour pour les appliquer aux mois ouverts.');
    }

    // ── Immobilisations ──────────────────────────────────────────────────

    public function immobilisations(Request $request): View
    {
        $this->autoriser('compta.view');
        $dejaSuivis = Immobilisation::whereNotNull('depense_id')->pluck('depense_id');

        return view('compta.immobilisations', [
            'arrete' => Immobilisation::arrete(),
            'biens' => Immobilisation::with('service')->orderBy('categorie')->orderBy('code')->get(),
            'services' => Service::where('is_active', true)->orderBy('nom')->get(['id', 'nom']),
            'equipements' => Equipement::orderBy('nom')->get(['id', 'nom']),
            'investissements' => Depense::whereIn('statut', ['approuvee', 'payee'])->whereHas('rubrique', fn ($q) => $q->where('nature', 'investissement'))
                ->whereNotIn('id', $dejaSuivis)->orderByDesc('date_depense')->limit(50)->get(),
            'peutEcrire' => $this->peut('compta.ecrire'),
        ]);
    }

    public function enregistrerImmobilisation(Request $request): RedirectResponse
    {
        $this->autoriser('compta.ecrire');
        $d = $request->validate([
            'designation' => 'required|string|max:200', 'categorie' => ['required', Rule::in(array_keys(PlanComptable::BIENS))],
            'date_acquisition' => 'required|date|before_or_equal:today|after:1970-01-01', 'valeur' => 'required|numeric|min:1',
            'duree_mois' => 'nullable|integer|min:0|max:600', 'numero_serie' => 'nullable|string|max:100',
            'depense_id' => 'nullable|uuid|exists:depenses,id|unique:immobilisations,depense_id',
            'equipement_id' => 'nullable|uuid|exists:equipements,id', 'service_id' => 'nullable|uuid|exists:services,id', 'observations' => 'nullable|string|max:1000',
        ], ['depense_id.unique' => 'Cette dépense est déjà suivie comme un bien.']);
        // Le montant d'un bien acheté est celui de sa dépense, au franc près.
        if (! empty($d['depense_id'])) {
            $d['valeur'] = Depense::whereKey($d['depense_id'])->value('montant_cdf');
        }
        $d['duree_mois'] = $d['duree_mois'] ?? PlanComptable::BIENS[$d['categorie']][3];
        $bien = Immobilisation::create([...$d, 'code' => Immobilisation::prochainCode()]);

        return back()->with('success', "Bien {$bien->code} enregistré : {$bien->designation}.");
    }

    public function sortirImmobilisation(Request $request, Immobilisation $bien): RedirectResponse
    {
        $this->autoriser('compta.ecrire');
        $d = $request->validate(['date_sortie' => 'required|date|before_or_equal:today|after_or_equal:'.$bien->date_acquisition->toDateString(), 'motif_sortie' => 'required|string|max:200'],
            ['motif_sortie.required' => 'Dites pourquoi le bien sort : vendu, volé, hors d\'usage…']);

        return $this->tenter(function () use ($bien, $d) {
            if ($bien->date_sortie) {
                throw new \RuntimeException('Ce bien est déjà sorti.');
            }
            $this->finance->verifierPeriodeOuverte($d['date_sortie']);
            $bien->update($d);
        }, "Bien {$bien->code} sorti du patrimoine.");
    }
}
