<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\OutilsDeGestion;
use App\Models\AbsenceAgent;
use App\Models\Agent;
use App\Models\BaremeCategorie;
use App\Models\BaremeGrade;
use App\Models\CategorieAgent;
use App\Models\ContratAgent;
use App\Models\ElementAgent;
use App\Models\GradeAgent;
use App\Models\RubriquePaie;
use App\Models\Service;
use App\Models\User;
use App\Services\PersonnelService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Le personnel : fiches, catégories et barèmes, contrats, congés.
 *
 * Les salaires ne s'affichent qu'à qui prépare ou valide la paie, ou gère le
 * personnel ; un agent, lui, ne voit que son propre dossier.
 */
class PersonnelController extends Controller
{
    use OutilsDeGestion;

    public function __construct(private readonly PersonnelService $personnel) {}

    public function index(Request $request): View|Response
    {
        $this->autoriser('personnel.manage', 'paie.preparer', 'paie.valider');
        $categorie = (string) $request->query('categorie');
        $grade = (string) $request->query('grade');
        $service = (string) $request->query('service');
        $statut = array_key_exists((string) $request->query('statut'), Agent::STATUTS) ? $request->query('statut') : '';
        $recherche = trim((string) $request->query('recherche'));
        $uuid = fn (string $v) => \Illuminate\Support\Str::isUuid($v) ? $v : null;

        $requete = Agent::with(['categorie', 'grade', 'service'])
            ->when($statut !== '', fn ($q) => $q->where('statut', $statut), fn ($q) => $q->where('statut', '<>', 'sorti'))
            ->when($uuid($categorie), fn ($q, $id) => $q->where('categorie_agent_id', $id))
            ->when($uuid($grade), fn ($q, $id) => $q->where('grade_agent_id', $id))
            // Pour n'oublier personne en classant.
            ->when($grade === 'aucune', fn ($q) => $q->whereNull('grade_agent_id'))
            ->when($uuid($service), fn ($q, $id) => $q->where('service_id', $id))
            ->when($recherche !== '', function ($q) use ($recherche) {
                $like = '%'.mb_strtolower($recherche).'%';
                $q->where(fn ($w) => $w->whereRaw("LOWER(nom || ' ' || COALESCE(postnom, '') || ' ' || prenom) LIKE ?", [$like])
                    ->orWhereRaw('LOWER(matricule) LIKE ?', [$like])->orWhereRaw("LOWER(COALESCE(fonction, '')) LIKE ?", [$like]));
            })->orderBy('nom')->orderBy('prenom');

        if ($request->query('format') === 'csv') {
            return $this->csv('personnel_'.now()->format('Y-m-d'),
                ['Matricule', 'Nom', 'Sexe', 'Catégorie', 'Classification', 'Fonction', 'Service', 'Régime', 'Embauche', 'Statut', 'Téléphone', 'N° CNSS', 'Personnes à charge', 'Paiement', 'Coordonnées'],
                $requete->get()->map(fn ($a) => [$a->matricule, $a->nom_complet, $a->sexe, $a->categorie?->libelle, $a->grade?->code, $a->fonction, $a->service?->nom, Agent::REGIMES[$a->regime] ?? $a->regime,
                    $a->date_embauche?->format('d/m/Y'), Agent::STATUTS[$a->statut] ?? $a->statut, $a->telephone, $a->numero_cnss, $a->personnes_a_charge, Agent::MODES_PAIEMENT[$a->mode_paiement] ?? '', $a->coordonneesPaiement()]));
        }

        return view('personnel.index', [
            'agents' => $requete->paginate(30)->withQueryString(),
            'effectifs' => $this->personnel->effectifs(),
            'parCategorie' => CategorieAgent::withCount(['agents' => fn ($q) => $q->where('statut', '<>', 'sorti')])->orderBy('ordre')->get()->where('agents_count', '>', 0),
            'contrats' => $this->personnel->contratsAFinir(),
            'sansFiche' => $this->peut('personnel.manage') ? $this->personnel->comptesSansFiche()->count() : 0,
            'categories' => CategorieAgent::orderBy('ordre')->get(), 'grades' => GradeAgent::orderBy('ordre')->get(), 'services' => Service::where('is_active', true)->orderBy('nom')->get(['id', 'nom']),
            'filtres' => compact('categorie', 'grade', 'service', 'statut', 'recherche'), 'peutGerer' => $this->peut('personnel.manage'),
        ]);
    }

    public function create(): View
    {
        $this->autoriser('personnel.manage');

        return view('personnel.form', $this->listes() + ['agent' => new Agent(['regime' => 'contractuel', 'statut' => 'actif', 'mode_paiement' => 'especes', 'soumis_cnss' => true, 'soumis_ipr' => true, 'devise_salaire' => 'CDF', 'matricule' => $this->personnel->matricule()])]);
    }

    public function edit(Agent $agent): View
    {
        $this->autoriser('personnel.manage');

        return view('personnel.form', $this->listes($agent) + ['agent' => $agent]);
    }

    private function listes(?Agent $agent = null): array
    {
        return [
            'categories' => CategorieAgent::where('est_actif', true)->orWhere('id', $agent?->categorie_agent_id)->orderBy('ordre')->get(),
            'grades' => GradeAgent::where('est_actif', true)->orWhere('id', $agent?->grade_agent_id)->orderBy('ordre')->get(),
            'services' => Service::where('is_active', true)->orderBy('nom')->get(['id', 'nom']),
            'comptes' => User::where('is_active', true)->whereNotIn('id', Agent::whereNotNull('user_id')->when($agent, fn ($q) => $q->whereKeyNot($agent->id))->select('user_id'))->orderBy('nom')->get(['id', 'nom', 'prenom', 'matricule']),
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $this->autoriser('personnel.manage');
        $agent = Agent::create([...$this->valider($request), 'establishment_id' => auth()->user()->establishment_id]);

        return redirect()->route('personnel.show', $agent)->with('success', "Fiche de {$agent->nom_complet} créée ({$agent->matricule}).");
    }

    public function update(Request $request, Agent $agent): RedirectResponse
    {
        $this->autoriser('personnel.manage');
        $agent->update($this->valider($request, $agent));

        return redirect()->route('personnel.show', $agent)->with('success', 'Fiche mise à jour.');
    }

    private function valider(Request $request, ?Agent $agent = null): array
    {
        $d = $request->validate([
            'matricule' => ['required', 'string', 'max:40', Rule::unique('agents', 'matricule')->ignore($agent?->id)],
            'nom' => 'required|string|max:100', 'postnom' => 'nullable|string|max:100', 'prenom' => 'required|string|max:100',
            'sexe' => 'nullable|in:M,F', 'date_naissance' => 'nullable|date|before:today', 'lieu_naissance' => 'nullable|string|max:150',
            'etat_civil' => ['nullable', Rule::in(array_keys(Agent::ETATS_CIVILS))], 'telephone' => 'nullable|string|max:40', 'email' => 'nullable|email|max:150',
            'adresse' => 'nullable|string|max:500', 'personne_a_prevenir' => 'nullable|string|max:200',
            'personnes_a_charge' => 'nullable|integer|min:0|max:30', 'enfants_a_charge' => 'nullable|integer|min:0|max:30',
            'categorie_agent_id' => 'required|uuid|exists:categories_agent,id', 'grade_agent_id' => 'nullable|uuid|exists:grades_agent,id', 'service_id' => 'nullable|uuid|exists:services,id',
            'user_id' => ['nullable', 'uuid', 'exists:users,id', Rule::unique('agents', 'user_id')->ignore($agent?->id)],
            'fonction' => 'nullable|string|max:150', 'regime' => ['required', Rule::in(array_keys(Agent::REGIMES))],
            'date_embauche' => 'nullable|date', 'statut' => ['nullable', Rule::in(['actif', 'suspendu'])],
            'numero_cnss' => 'nullable|string|max:50', 'numero_ordre' => 'nullable|string|max:50',
            'salaire_base' => 'nullable|numeric|min:0', 'devise_salaire' => 'nullable|in:CDF,USD', 'devise_paie' => 'nullable|in:CDF,USD',
            'mode_paiement' => ['required', Rule::in(array_keys(Agent::MODES_PAIEMENT))],
            'banque' => 'nullable|string|max:100', 'numero_compte' => 'nullable|string|max:100', 'numero_mobile_money' => 'nullable|string|max:40',
            'observations' => 'nullable|string|max:2000',
        ], ['categorie_agent_id.required' => 'Choisissez la catégorie : c\'est elle qui donne le barème de paie.', 'matricule.unique' => 'Ce matricule est déjà attribué.']);

        $d['soumis_cnss'] = $request->boolean('soumis_cnss');
        $d['soumis_ipr'] = $request->boolean('soumis_ipr');
        $d['personnes_a_charge'] = (int) ($d['personnes_a_charge'] ?? 0);
        $d['enfants_a_charge'] = (int) ($d['enfants_a_charge'] ?? 0);
        $d['devise_salaire'] ??= 'CDF';
        // Un agent sorti ne revient en service que par « Réintégrer ».
        if (empty($d['statut']) || $agent?->statut === 'sorti') {
            unset($d['statut']);
        }

        return $d;
    }

    public function show(Agent $agent): View
    {
        $this->autoriser('personnel.manage', 'paie.preparer', 'paie.valider');

        return view('personnel.show', [
            'agent' => $agent->load(['categorie.baremes.rubrique', 'grade.baremes.rubrique', 'service', 'user', 'contrats', 'elements.rubrique', 'avances']),
            'absences' => $agent->absences()->with('decidePar')->limit(20)->get(),
            'bulletins' => $agent->bulletins()->with('periode')->whereHas('periode', fn ($q) => $q->where('statut', '<>', 'brouillon'))
                ->join('periodes_paie', 'periodes_paie.id', '=', 'bulletins_paie.periode_paie_id')->orderByDesc('periodes_paie.mois')->select('bulletins_paie.*')->limit(12)->get(),
            'conges' => $this->personnel->conges($agent),
            'rubriques' => RubriquePaie::where('est_actif', true)->orderBy('ordre')->get(),
            'peutGerer' => $this->peut('personnel.manage'), 'peutPaie' => $this->peut('paie.preparer'),
        ]);
    }

    public function sortie(Request $request, Agent $agent): RedirectResponse
    {
        $this->autoriser('personnel.manage');
        if ($request->boolean('reintegrer')) {
            $agent->update(['statut' => 'actif', 'date_sortie' => null, 'motif_sortie' => null]);

            return back()->with('success', "{$agent->nom_complet} est de nouveau en service.");
        }
        $d = $request->validate(['date_sortie' => 'required|date', 'motif_sortie' => 'required|string|max:150'], ['motif_sortie.required' => 'Indiquez le motif : démission, retraite, fin de contrat…']);
        $agent->update([...$d, 'statut' => 'sorti']);
        $reste = $agent->avances()->whereIn('statut', ['versee'])->get()->sum(fn ($a) => $a->reste());

        return back()->with('success', "Sortie de {$agent->nom_complet} enregistrée.".($reste > 0 ? ' Attention : il reste '.number_format($reste, 0, ',', ' ').' FC d\'avances à récupérer.' : ''));
    }

    public function importer(): RedirectResponse
    {
        $this->autoriser('personnel.manage');
        $n = $this->personnel->importerComptes();

        return back()->with('success', "{$n} fiche(s) ouverte(s) depuis les comptes. Vérifiez la catégorie de chacun.");
    }

    // ── Contrats ─────────────────────────────────────────────────────────

    public function enregistrerContrat(Request $request, Agent $agent): RedirectResponse
    {
        $this->autoriser('personnel.manage');
        $d = $request->validate([
            'type' => ['required', Rule::in(array_keys(ContratAgent::TYPES))], 'reference' => 'nullable|string|max:100',
            'date_debut' => 'required|date', 'date_fin' => ['nullable', 'date', 'after:date_debut', Rule::requiredIf(in_array($request->input('type'), ['cdd', 'stage', 'journalier'], true))],
            'fin_essai' => 'nullable|date|after_or_equal:date_debut', 'document' => 'nullable|file|max:8192|mimes:pdf,jpg,jpeg,png', 'observations' => 'nullable|string|max:1000',
        ], ['date_fin.required' => 'Ce type de contrat a une date de fin.', 'date_fin.after' => 'La fin vient après le début.']);
        if ($request->hasFile('document')) {
            $d['document_path'] = $request->file('document')->store('contrats', 'local');
        }
        unset($d['document']);
        $agent->contrats()->create([...$d, 'saisi_par' => auth()->id()]);

        return back()->with('success', 'Contrat enregistré.');
    }

    public function documentContrat(ContratAgent $contrat): Response
    {
        $this->autoriser('personnel.manage');
        abort_unless($contrat->document_path && Storage::disk('local')->exists($contrat->document_path), 404);

        return Storage::disk('local')->response($contrat->document_path);
    }

    // ── Primes et retenues propres à l'agent ─────────────────────────────

    public function ajouterElement(Request $request, Agent $agent): RedirectResponse
    {
        $this->autoriser('paie.preparer');
        $d = $request->validate([
            'rubrique_paie_id' => 'required|uuid|exists:rubriques_paie,id', 'valeur' => 'required|numeric|min:0', 'devise' => 'required|in:CDF,USD',
            'du' => 'nullable|date', 'au' => 'nullable|date|after_or_equal:du', 'motif' => 'nullable|string|max:200',
        ]);
        $agent->elements()->create($d);

        return back()->with('success', 'Élément de paie ajouté : il comptera au prochain calcul.');
    }

    public function retirerElement(ElementAgent $element): RedirectResponse
    {
        $this->autoriser('paie.preparer');
        $element->delete();

        return back()->with('success', 'Élément retiré. Les bulletins déjà validés ne changent pas.');
    }

    // ── Congés et absences ───────────────────────────────────────────────

    public function absences(Request $request): View
    {
        $this->autoriser('personnel.manage');
        $mois = \Illuminate\Support\Carbon::createFromFormat('!Y-m-d', $this->moisDemande($request).'-01');

        return view('personnel.absences', [
            'mois' => $mois,
            'aDecider' => AbsenceAgent::with(['agent.categorie', 'agent.service'])->where('statut', 'demandee')->orderBy('du')->limit(100)->get(),
            'duMois' => AbsenceAgent::with(['agent.categorie', 'agent.service', 'decidePar'])->where('statut', '<>', 'demandee')
                ->where('du', '<=', $mois->copy()->endOfMonth()->toDateString())->where('au', '>=', $mois->toDateString())->orderBy('du')->paginate(50)->withQueryString(),
            'agents' => Agent::where('statut', 'actif')->orderBy('nom')->get(['id', 'matricule', 'nom', 'postnom', 'prenom']),
        ]);
    }

    public function enregistrerAbsence(Request $request): RedirectResponse
    {
        $this->autoriser('personnel.manage');
        $d = $request->validate([
            'agent_id' => 'required|uuid|exists:agents,id', 'type' => ['required', Rule::in(array_keys(AbsenceAgent::TYPES))],
            'du' => 'required|date', 'au' => 'required|date|after_or_equal:du', 'motif' => 'nullable|string|max:1000',
        ], ['au.after_or_equal' => 'Le dernier jour ne peut précéder le premier.']);

        return $this->tenter(fn () => $this->personnel->demanderAbsence(Agent::findOrFail($d['agent_id']), $d['type'], $d['du'], $d['au'], $d['motif'] ?? null, true),
            fn ($a) => "Absence enregistrée : {$a->jours} jour(s) ouvrable(s).");
    }

    public function deciderAbsence(Request $request, AbsenceAgent $absence): RedirectResponse
    {
        $this->autoriser('personnel.manage');
        $d = $request->validate(['statut' => ['required', Rule::in(['approuvee', 'refusee'])], 'reponse' => 'nullable|string|max:1000|required_if:statut,refusee'],
            ['reponse.required_if' => 'Un refus se motive.']);
        if ($absence->statut !== 'demandee') {
            return back()->with('error', 'Cette demande a déjà reçu sa réponse.');
        }
        if ($absence->agent?->user_id === auth()->id() && ! auth()->user()->hasRole('super_admin')) {
            return back()->with('error', 'On ne s\'accorde pas un congé à soi-même.');
        }
        $absence->update([...$d, 'decide_par' => auth()->id(), 'decide_le' => now()]);

        return back()->with('success', 'Réponse enregistrée : '.mb_strtolower(AbsenceAgent::STATUTS[$d['statut']]).'.');
    }

    // ── Catégories, barèmes, rubriques ───────────────────────────────────

    public function categories(): View
    {
        $this->autoriser('personnel.manage', 'paie.preparer', 'paie.valider');

        return view('personnel.categories', [
            'categories' => CategorieAgent::with('baremes.rubrique')->withCount([
                'agents' => fn ($q) => $q->where('statut', '<>', 'sorti'),
                // Ceux qui n'ont que la catégorie pour leur donner un salaire.
                'agents as sans_salaire_count' => fn ($q) => $q->where('statut', '<>', 'sorti')->whereNull('salaire_base')->whereNotIn('regime', ['etat', 'stagiaire'])
                    ->whereDoesntHave('grade', fn ($g) => $g->where('salaire_base', '>', 0)),
            ])->orderBy('ordre')->get(),
            'rubriques' => RubriquePaie::orderBy('ordre')->get(),
            'peutRegler' => $this->peut('paie.valider', 'personnel.manage'),
        ]);
    }

    public function enregistrerCategorie(Request $request, ?CategorieAgent $categorie = null): RedirectResponse
    {
        $this->autoriser('paie.valider', 'personnel.manage');
        $d = $request->validate([
            'code' => ['required', 'string', 'max:20', Rule::unique('categories_agent', 'code')->ignore($categorie?->id)],
            'libelle' => 'required|string|max:150', 'salaire_base' => 'nullable|numeric|min:0', 'devise' => 'required|in:CDF,USD',
            'bareme' => 'nullable|array', 'bareme.*.valeur' => 'nullable|numeric|min:0', 'bareme.*.devise' => 'nullable|in:CDF,USD',
        ], ['code.unique' => 'Ce code est déjà pris.']);

        DB::transaction(function () use ($d, $categorie) {
            $entete = ['code' => mb_strtoupper($d['code']), 'libelle' => $d['libelle'], 'salaire_base' => $d['salaire_base'] ?? 0, 'devise' => $d['devise']];
            $categorie = $categorie?->exists ? tap($categorie)->update($entete) : CategorieAgent::create($entete + ['ordre' => (int) CategorieAgent::max('ordre') + 1]);
            $this->enregistrerBareme(BaremeCategorie::class, ['categorie_agent_id' => $categorie->id], $d['bareme'] ?? []);
        });

        return back()->with('success', "Catégorie « {$d['libelle']} » enregistrée.");
    }

    /** Une valeur vide ou nulle retire la ligne du barème. */
    private function enregistrerBareme(string $modele, array $a, array $bareme): void
    {
        $connues = RubriquePaie::pluck('id')->flip();
        foreach ($bareme as $rubriqueId => $ligne) {
            if (! $connues->has($rubriqueId)) {
                continue;
            }
            $cle = $a + ['rubrique_paie_id' => $rubriqueId];
            (float) ($ligne['valeur'] ?? 0) > 0
                ? $modele::updateOrCreate($cle, ['valeur' => $ligne['valeur'], 'devise' => $ligne['devise'] ?? 'CDF'])
                : $modele::where($cle)->delete();
        }
    }

    // ── Classification professionnelle ───────────────────────────────────

    public function classification(): View
    {
        $this->autoriser('personnel.manage', 'paie.preparer', 'paie.valider');

        return view('personnel.classification', [
            'grades' => GradeAgent::with('baremes.rubrique')->withCount(['agents' => fn ($q) => $q->where('statut', '<>', 'sorti')])->orderBy('ordre')->orderBy('code')->get(),
            'sansGrade' => Agent::where('statut', '<>', 'sorti')->whereNull('grade_agent_id')->count(),
            'rubriques' => RubriquePaie::where('est_actif', true)->orderBy('ordre')->get(),
            'peutRegler' => $this->peut('paie.valider', 'personnel.manage'), 'peutGerer' => $this->peut('personnel.manage'),
        ]);
    }

    public function enregistrerGrade(Request $request, ?GradeAgent $grade = null): RedirectResponse
    {
        $this->autoriser('paie.valider', 'personnel.manage');
        $request->merge(['code' => mb_strtoupper(trim((string) $request->input('code')))]);
        $d = $request->validate([
            'code' => ['required', 'string', 'max:20', Rule::unique('grades_agent', 'code')->ignore($grade?->id)],
            'libelle' => 'required|string|max:150', 'groupe' => 'nullable|string|max:80', 'ordre' => 'nullable|integer|min:0|max:999',
            'salaire_base' => 'nullable|numeric|min:0', 'devise' => 'required|in:CDF,USD', 'unite' => 'required|in:mois,jour',
            'bareme' => 'nullable|array', 'bareme.*.valeur' => 'nullable|numeric|min:0', 'bareme.*.devise' => 'nullable|in:CDF,USD',
        ], ['code.unique' => 'Ce code est déjà pris.', 'code.required' => 'Donnez un code : M1, M2, C1…']);

        DB::transaction(function () use ($d, $grade, $request) {
            $entete = [
                'code' => $d['code'], 'libelle' => $d['libelle'], 'groupe' => $d['groupe'] ?? null, 'ordre' => $d['ordre'] ?? (int) GradeAgent::max('ordre') + 1,
                'salaire_base' => $d['salaire_base'] ?? 0, 'devise' => $d['devise'], 'par_jour' => $d['unite'] === 'jour',
                'est_actif' => $grade?->exists ? $request->boolean('est_actif') : true,
            ];
            $grade = $grade?->exists ? tap($grade)->update($entete) : GradeAgent::create($entete);
            $this->enregistrerBareme(BaremeGrade::class, ['grade_agent_id' => $grade->id], $d['bareme'] ?? []);
        });

        return redirect()->route('personnel.classification')->with('success', "Classification {$d['code']} enregistrée. Elle comptera au prochain calcul de la paie.");
    }

    /** Classe d'un coup les agents cochés dans la liste. */
    public function classer(Request $request): RedirectResponse
    {
        $this->autoriser('personnel.manage');
        $d = $request->validate([
            'agents' => 'required|array|max:500', 'agents.*' => 'uuid', 'grade_agent_id' => ['required', Rule::when($request->input('grade_agent_id') !== 'aucune', ['uuid', 'exists:grades_agent,id'])],
        ], ['agents.required' => 'Cochez au moins un agent.', 'grade_agent_id.required' => 'Choisissez la classification à donner.']);
        $grade = $d['grade_agent_id'] === 'aucune' ? null : GradeAgent::findOrFail($d['grade_agent_id']);
        $n = Agent::whereIn('id', $d['agents'])->update(['grade_agent_id' => $grade?->id]);

        return back()->with('success', $grade ? "{$n} agent(s) classé(s) {$grade->code}." : "Classification retirée à {$n} agent(s).");
    }

    public function enregistrerRubrique(Request $request, ?RubriquePaie $rubrique = null): RedirectResponse
    {
        $this->autoriser('paie.valider', 'personnel.manage');
        $request->merge(['code' => mb_strtoupper(trim((string) $request->input('code')))]);
        $d = $request->validate([
            'code' => ['required', 'string', 'max:20', Rule::unique('rubriques_paie', 'code')->ignore($rubrique?->id), Rule::notIn(RubriquePaie::RESERVES)],
            'libelle' => 'required|string|max:150', 'sens' => ['required', Rule::in(array_keys(RubriquePaie::SENS))], 'mode' => ['required', Rule::in(array_keys(RubriquePaie::MODES))],
        ], ['code.not_in' => 'Ce code est réservé aux lignes calculées.']);
        foreach (['imposable', 'cotisable', 'proratisee', 'a_reverser'] as $case) {
            $d[$case] = $request->boolean($case);
        }
        $d['est_actif'] = $rubrique?->exists ? $request->boolean('est_actif') : true;
        $rubrique?->exists ? $rubrique->update($d) : RubriquePaie::create($d + ['ordre' => (int) RubriquePaie::max('ordre') + 1]);

        return back()->with('success', "Rubrique de paie « {$d['libelle']} » enregistrée.");
    }
}
