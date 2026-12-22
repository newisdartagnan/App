<?php

namespace App\Http\Controllers;

use App\Models\Lit;
use App\Models\Service;
use App\Models\Visit;
use App\Services\TacheService;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

/**
 * Accès rapides : la page d'arrivée après connexion.
 *
 * Elle répond à trois questions dans l'ordre où on se les pose en prenant
 * son poste : qui cherche-t-on (recherche patient), qu'est-ce qui m'attend
 * (mes tâches), où aller (raccourcis rangés par domaine). Chaque raccourci
 * est gardé par une permission : on ne montre que ce que l'agent peut faire.
 */
class DashboardController extends Controller
{
    public function index(TacheService $taches): View
    {
        $user = auth()->user();
        $admin = $user->hasAnyRole(['super_admin', 'directeur']);
        $peut = fn (string ...$droits) => $admin || collect($droits)->contains(fn ($d) => $user->can($d));

        $stats = [
            'consultations' => Visit::whereJour('date_entree', today())->where('type', 'consultation_externe')->count(),
            'urgences' => Visit::whereJour('date_entree', today())->where('type', 'urgence')->count(),
            'admissions' => Visit::whereJour('date_entree', today())->count(),
            'lits_occupes' => Lit::where('is_active', true)->where('statut', 'occupe')->count(),
            'lits_total' => Lit::where('is_active', true)->count(),
        ];

        // [domaine => [[titre, description, icône, route principale, route « nouveau », visible]]]
        $domaines = [
            'Accueil et patients' => ['bleu', [
                ['Patients', 'Retrouver, enregistrer, ouvrir un dossier', '🧑‍🤝‍🧑', 'patients.index', 'patients.create', $peut('patient.view', 'patient.create')],
                ['Consultations', 'File d\'attente des médecins', '🩺', 'consultations.index', null, $peut('consultation.view', 'consultation.create')],
                ['Urgences', 'Triage et prise en charge', '🚑', 'urgences.index', null, $peut('consultation.view', 'soin.execute')],
                ['Agenda', 'Rendez-vous et convocations', '📅', 'agenda.index', null, $peut('patient.view')],
            ]],
            'Soins et plateau technique' => ['vert', [
                ['Hospitalisation', 'Admissions, lits, dossiers de soins', '🛏️', 'services.index', null, $peut('soin.execute', 'consultation.view')],
                ['Laboratoire', 'Examens demandés et résultats', '🔬', 'labo.index', 'catalogue.examens.create', $peut('labo.view', 'labo.validate')],
                ['Imagerie', 'Techniques et comptes rendus', '🩻', 'imagerie.index', 'catalogue.imagerie.create', $peut('labo.view', 'labo.validate')],
                ['Ambulances', 'Sorties et retours', '🚐', 'ambulances.index', null, $peut('ambulance.manage')],
            ]],
            'Pharmacie et stock' => ['violet', [
                ['Pharmacie', 'Ordonnances à servir, officines', '💊', 'officines.tableau', null, $peut('dispensation.execute', 'stock.view')],
                ['Produits et intrants', 'Catalogue des produits', '🧴', 'pharmacie.medicaments', null, $peut('stock.view', 'stock.adjust')],
                ['Grand dépôt', 'Commandes, réceptions, inventaires', '🏬', 'grand-depot.tableau', null, $peut('depot.manage', 'stock.receive')],
            ]],
            'Caisse et finances' => ['ambre', [
                ['Caisse', 'Factures et encaissements', '🧾', 'caisse.index', null, $peut('facture.create', 'paiement.receive')],
                ['Finances', 'Dépenses, trésorerie, budget', '💰', 'finance.tableau', 'finance.depenses.create', $peut('finance.view', 'finance.depense', 'finance.valider')],
                ['Comptabilité', 'Production, créances, budget', '📒', 'compta.tableau', null, $peut('compta.view', 'rapport.financier.view')],
                ['Personnel et paie', 'Agents, congés, salaires', '💵', 'personnel.index', 'personnel.create', $peut('personnel.manage', 'paie.preparer', 'paie.valider')],
                ['Rapports', 'Activité, caisse, SNIS', '📊', 'rapports.index', null, $peut('rapport.view', 'rapport.financier.view', 'labo.view', 'stock.view')],
            ]],
            'Administration' => ['ardoise', [
                ['Services et locaux', 'Unités de soins, salles, lits', '🏥', 'catalogue.services.index', 'catalogue.services.create', $peut('settings.manage')],
                ['Tarification', 'Catégories de convention, actes', '🏷️', 'tarification.categories', 'tarification.actes.create', $peut('settings.manage', 'facture.annuler')],
                ['Utilisateurs', 'Comptes, rôles et permissions', '🧑‍⚕️', 'utilisateurs.index', 'roles.create', $peut('user.manage')],
                ['Maintenance', 'Sauvegardes, sessions ouvertes', '🧰', 'maintenance.index', null, $user->hasRole('super_admin') || $user->can('maintenance.manage')],
            ]],
        ];

        $raccourcis = collect($domaines)
            ->map(fn ($d) => [
                'couleur' => $d[0],
                'liens' => collect($d[1])
                    ->filter(fn ($l) => $l[5] && Route::has($l[3]))
                    ->map(fn ($l) => (object) [
                        'titre' => $l[0], 'description' => $l[1], 'icone' => $l[2],
                        'url' => route($l[3]),
                        'nouveau' => $l[4] && Route::has($l[4]) ? route($l[4]) : null,
                    ])->values(),
            ])
            ->filter(fn ($d) => $d['liens']->isNotEmpty());

        $sections = $taches->pour($user);

        $services = Service::where('is_active', true)
            ->withCount([
                'lits as lits_total' => fn ($q) => $q->where('is_active', true),
                'lits as lits_occupes' => fn ($q) => $q->where('is_active', true)->where('statut', 'occupe'),
            ])
            ->orderBy('nom')->get();

        return view('dashboard', [
            'stats' => $stats,
            'raccourcis' => $raccourcis,
            'taches' => collect($sections)->map(fn ($s) => ['titre' => $s['titre'], 'icone' => $s['icone'], 'nombre' => $s['elements']->count()]),
            'nbTaches' => $taches->total($sections),
            'services' => $services,
        ]);
    }
}
