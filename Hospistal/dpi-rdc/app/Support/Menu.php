<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Route;

/**
 * Le menu de l'application, en un seul endroit.
 *
 * Il sert trois fois : la barre de navigation (huit rubriques au lieu de
 * seize liens), la page de chaque rubrique, et le fil d'Ariane affiché en
 * tête de chaque écran — qui ramène toujours à sa rubrique. L'assistant s'en
 * sert aussi pour dire « où faire quoi ».
 *
 * Chaque lien : libellé, route, paramètres, description, mots-clés (pour
 * l'assistant), motifs de routes rattachées, et la règle d'accès.
 */
class Menu
{
    /**
     * @return array<string, array{libelle: string, icone: string, description: string, liens: array<int, array>}>
     */
    public static function definition(): array
    {
        return [
            'patients' => [
                'libelle' => 'Patients', 'icone' => '🧑‍🤝‍🧑',
                'description' => 'Accueil, dossiers, consultations, urgences et rendez-vous.',
                'liens' => [
                    ['Tous les patients', 'patients.index', [], 'Retrouver, enregistrer, ouvrir un dossier', 'patient dossier enregistrer nouveau inscrire identité carte photo empreinte relation famille vaccination méthode paiement', ['patients.*', 'dossier.*', 'recherche'], ['patient.view', 'patient.create']],
                    ['Mes tâches', 'taches.index', [], 'Ce qui attend votre poste', 'tâche attente travail bip à faire', ['taches.*'], null],
                    ['Urgences', 'urgences.index', [], 'Triage et prise en charge des urgences', 'urgence triage', ['urgences.*'], ['consultation.view', 'soin.execute', 'patient.view']],
                    ['Consultations', 'consultations.index', [], 'File d\'attente des médecins, consultations', 'consultation médecin file attente diagnostic ordonnance prescrire', ['consultations.*', 'visites.consulter', 'visites.triage', 'prescriptions.*'], ['consultation.view', 'consultation.create']],
                    ['Agenda des rendez-vous', 'agenda.index', [], 'Rendez-vous et convocations', 'rendez-vous agenda convocation', ['agenda.*'], ['patient.view']],
                    ['Disponibilité des médecins', 'disponibilites.index', [], 'Présences et absences des médecins', 'disponibilité absence garde', ['disponibilites.*'], ['patient.view']],
                    ['Planification familiale', 'prevention.pf', [], 'Registre de planification familiale', 'planification familiale contraception pf', ['prevention.pf'], ['soin.execute']],
                    ['Vaccination (PEV)', 'prevention.pev', [], 'Programme élargi de vaccination', 'vaccin vaccination pev carnet', ['prevention.pev', 'prevention.patient'], ['soin.execute']],
                ],
            ],
            'soins' => [
                'libelle' => 'Soins', 'icone' => '🩺',
                'description' => 'Hospitalisation, soins infirmiers et plateau technique.',
                'liens' => [
                    ['Admissions et séjours', 'visites.index', ['type' => 'hospitalisation'], 'Admissions, séjours, sorties', 'admission hospitaliser séjour sortie bulletin lit', ['visites.index', 'visites.show', 'visites.bulletin', 'parcours.chronologie', 'parcours.attente'], ['patient.view']],
                    ['Services d\'hospitalisation', 'services.index', [], 'Patients par service, dossier de soins', 'service hospitalisation dossier infirmier soins traitement administration bilan hydrique', ['services.*', 'infirmier.*', 'mar.*', 'bilan-hydrique.*'], ['soin.execute', 'consultation.view', 'patient.view']],
                    ['Diète et ménage', 'diete.index', [], 'Régimes alimentaires et ménage', 'diète repas ménage', ['diete.*'], ['soin.execute', 'patient.view']],
                    ['Nutrition', 'nutrition.index', [], 'Registre nutritionnel (UNTA, UNTI, UNS)', 'nutrition malnutrition unta unti', ['nutrition.*'], ['soin.execute']],
                    ['Laboratoire', 'labo.index', [], 'Examens demandés et résultats', 'laboratoire examen analyse résultat bon prélèvement', ['labo.*', 'examens.*'], ['labo.view', 'labo.create', 'labo.validate']],
                    ['Imagerie', 'imagerie.index', [], 'Échographie, radiographie, comptes rendus', 'imagerie échographie radio scanner', ['imagerie.*', 'labo-imagerie.*'], ['labo.view', 'labo.create', 'labo.validate']],
                    ['Bloc opératoire', 'bloc.programme', [], 'Programme opératoire et interventions', 'bloc opération chirurgie intervention acte', ['bloc.*', 'actes.*'], ['patient.view']],
                    ['Maternité', 'maternite.index', [], 'Grossesses, CPN, accouchements', 'maternité grossesse accouchement cpn prénatale', ['maternite.*'], ['patient.view']],
                    ['Dialyse', 'dialyse.index', [], 'Séances de dialyse', 'dialyse rein séance', ['dialyse.*'], ['patient.view']],
                    ['Banque de sang', 'banque-sang.index', [], 'Poches, donneurs, transfusions', 'sang transfusion poche donneur', ['banque-sang.*'], ['patient.view']],
                    ['Examens spécialisés', 'examens-specialises.index', [], 'ECG, endoscopie, explorations', 'examen spécialisé ecg endoscopie', ['examens-specialises.*'], ['patient.view']],
                    ['Équipements', 'equipements.index', [], 'Appareils et maintenance', 'équipement appareil panne', ['equipements.*'], ['patient.view']],
                    ['Ambulances', 'ambulances.index', [], 'Sorties et retours d\'ambulance', 'ambulance évacuation transfert véhicule', ['ambulances.*'], ['ambulance.manage']],
                ],
            ],
            'pharmacie' => [
                'libelle' => 'Pharmacie', 'icone' => '💊',
                'description' => 'Officines, distribution, produits et grand dépôt.',
                'liens' => [
                    ['Pharmacie et officines', 'officines.tableau', [], 'Ordonnances à servir, stock des officines', 'pharmacie officine ordonnance distribuer dispenser stock réquisition', ['officines.*', 'pharmacie.dashboard', 'pharmacie.prescription', 'pharmacie.prescriptions', 'pharmacie.stock', 'requisitions.*'], ['dispensation.execute', 'stock.view']],
                    ['Produits et intrants', 'pharmacie.medicaments', [], 'Catalogue des produits pharmaceutiques', 'produit médicament intrant catalogue', ['pharmacie.medicaments'], ['stock.view', 'stock.adjust']],
                    ['Grand dépôt', 'grand-depot.tableau', [], 'Commandes, réceptions, inventaires, péremptions', 'dépôt commande fournisseur réception inventaire péremption périmé destruction cmm', ['grand-depot.*'], ['depot.manage', 'stock.receive']],
                ],
            ],
            'caisse' => [
                'libelle' => 'Caisse et finances', 'icone' => '💰',
                'description' => 'Factures, encaissements, acomptes, conventions et recouvrement.',
                'liens' => [
                    ['Guichet et factures', 'caisse.index', [], 'Factures et encaissements', 'caisse facture payer encaisser reçu', ['caisse.index', 'caisse.show', 'caisse.imprimer', 'caisse.journal'], ['facture.create', 'paiement.receive']],
                    ['Billetage de caisse', 'caisse.billetage', [], 'Arrêté de caisse par coupures', 'billetage coupure arrêté', ['caisse.billetage*'], ['paiement.receive']],
                    ['Acomptes de soins', 'acomptes.index', [], 'Avances versées par les patients', 'acompte avance caution', ['acomptes.*'], ['facture.create', 'paiement.receive']],
                    ['Forfaits', 'forfaits.index', [], 'Forfaits de soins', 'forfait', ['forfaits.*'], ['facture.create']],
                    ['Avoirs et remises', 'avoirs.index', [], 'Annulations et remises', 'avoir remise annuler', ['avoirs.*'], ['facture.annuler', 'rapport.financier.view']],
                    ['Conventions et sociétés', 'conventions.index', [], 'Factures des conventions', 'convention société assurance mutuelle tiers payant', ['conventions.index', 'conventions.show', 'conventions.imprimer', 'bpc.*'], ['facture.create']],
                    ['Dettes à recouvrer', 'conventions.dettes', [], 'Ce que les conventions doivent', 'dette recouvrer impayé', ['conventions.dettes'], ['facture.create']],
                    ['Tableau de recouvrement', 'recouvrement.index', [], 'Relances et rejets', 'recouvrement relance rejet', ['recouvrement.*'], ['facture.annuler', 'rapport.financier.view']],
                ],
            ],
            'comptabilite' => [
                'libelle' => 'Comptabilité', 'icone' => '📒',
                'description' => 'Production, dettes et créances, trésorerie, budget, personnel et paie.',
                'liens' => [
                    ['Tableau comptable', 'compta.tableau', [], 'Production, encaissements, dettes et budget du mois', 'comptabilité tableau bord ensemble', ['compta.tableau'], ['compta.view', 'rapport.financier.view']],
                    ['Production', 'compta.production', [], 'Ce qui est facturé : assurances, ticket modérateur, patients payants', 'production chiffre affaires facturé ticket modérateur service médecin acte', ['compta.production'], ['compta.view', 'rapport.financier.view']],
                    ['Créances échues', 'compta.creances', [], 'Qui doit à l\'hôpital, et depuis quand', 'créance échue dette patient assurance ticket modérateur balance âgée engagement échéance', ['compta.creances*', 'compta.engagements.*'], ['compta.view', 'rapport.financier.view']],
                    ['Dettes fournisseurs', 'compta.fournisseurs', [], 'Ce que l\'hôpital doit, et quand payer', 'fournisseur dette échéance payer', ['compta.fournisseurs*'], ['compta.view', 'finance.view']],
                    ['Budget', 'finance.budget', [], 'Prévu, engagé, dépensé, disponible', 'budget prévu réalisé rubrique dépassement disponible', ['finance.budget*'], ['finance.view', 'finance.valider']],
                    ['Trésorerie à venir', 'finance.previsions', [], 'Entrées et sorties attendues des prochains mois', 'prévision trésorerie avenir solde', ['finance.previsions'], ['finance.view', 'finance.valider', 'compta.view']],
                    ['Gestion financière', 'finance.tableau', [], 'Dépenses, comptes de trésorerie, clôture du mois', 'finance dépense trésorerie banque mobile money résultat clôture transfert', ['finance.*'], ['finance.view', 'finance.depense', 'finance.valider']],
                    ['Personnel', 'personnel.index', [], 'Fiches, contrats, congés, barèmes, classification', 'personnel agent contrat congé absence embauche catégorie classification grade M1 M2 M3 barème salaire', ['personnel.*'], ['personnel.manage', 'paie.preparer', 'paie.valider']],
                    ['Paie', 'paie.index', [], 'Bulletins, livre de paie, CNSS et IPR, avances', 'paie salaire bulletin fiche de paie quinzaine courriel mail cnss ipr inpp onem avance net payer', ['paie.*'], ['paie.preparer', 'paie.valider']],
                    ['Livres comptables', 'compta.journal', [], 'Journal, grand livre, balance, résultat, bilan', 'journal grand livre balance bilan résultat écriture compte plan comptable immobilisation amortissement', ['compta.*'], ['compta.view']],
                ],
            ],
            'pilotage' => [
                'libelle' => 'Pilotage', 'icone' => '📊',
                'description' => 'Statistiques, rapports d\'activité et canevas SNIS.',
                'liens' => [
                    ['Rapports', 'rapports.index', [], 'Patients, pharmacie, labo, caisse, services', 'rapport registre export csv', ['rapports.*'], ['rapport.view', 'rapport.financier.view', 'labo.view', 'stock.view', 'ambulance.manage']],
                    ['Statistiques', 'statistiques.index', [], 'Tableaux de bord d\'activité', 'statistique indicateur graphique', ['statistiques.*'], null],
                    ['Canevas SNIS', 'snis.index', [], 'Rapport mensuel à la zone de santé', 'snis canevas dhis2 zone de santé', ['snis.*'], 'roles:super_admin,directeur,infirmier_chef,agent_admin'],
                    ['Mon temps d\'utilisation', 'parcours.moi', [], 'Votre activité dans l\'application', 'temps utilisation', ['parcours.moi', 'parcours.profil'], null],
                ],
            ],
            'administration' => [
                'libelle' => 'Administration', 'icone' => '⚙️',
                'description' => 'Paramétrage, catalogue, utilisateurs et maintenance.',
                'liens' => [
                    ['Paramétrage', 'parametres.index', [], 'Devises, taux, remises, tarifs publics', 'paramètre taux devise tarif prix', ['parametres.*', 'tarifs.*'], ['settings.manage', 'facture.create']],
                    ['Conventions et assurances', 'assurances.index', [], 'Contrats des conventions', 'assurance convention contrat', ['assurances.*'], ['settings.manage', 'facture.annuler']],
                    ['Tarification : catégories et actes', 'tarification.categories', [], 'Catégories A, B, C… et fiches d\'actes', 'tarification catégorie coefficient fonction tarifaire fiche acte', ['tarification.*'], ['settings.manage', 'facture.annuler']],
                    ['Examens de laboratoire', 'catalogue.examens.index', [], 'Catalogue des examens et normes', 'catalogue examen paramètre norme valeur référence', ['catalogue.examens.*'], ['settings.manage', 'labo.validate']],
                    ['Techniques d\'imagerie', 'catalogue.imagerie.index', [], 'Catalogue de l\'imagerie', 'catalogue imagerie technique', ['catalogue.imagerie.*'], ['settings.manage', 'labo.validate']],
                    ['Services, locaux et lits', 'catalogue.services.index', [], 'Unités de soins, salles et lits', 'service local salle chambre lit', ['catalogue.services.*', 'catalogue.locaux.*', 'catalogue.lits.*'], ['settings.manage', 'soin.execute']],
                    ['Méthodes de paiement', 'methodes-paiement.index', [], 'Mutuelles, abonnements, paiement direct', 'méthode paiement mutuelle abonnement', ['methodes-paiement.*'], ['settings.manage', 'facture.create']],
                    ['Utilisateurs', 'utilisateurs.index', [], 'Comptes du personnel et activités', 'utilisateur compte personnel mot de passe activité', ['utilisateurs.*'], ['user.manage']],
                    ['Rôles et permissions', 'roles.index', [], 'Fonctions du personnel et leurs droits', 'rôle permission droit fonction', ['roles.*'], ['user.manage']],
                    ['Maintenance', 'maintenance.index', [], 'Sauvegardes, sessions ouvertes', 'maintenance sauvegarde backup déconnecter', ['maintenance.*'], ['maintenance.manage']],
                ],
            ],
            'compte' => [
                'libelle' => 'Mon espace', 'icone' => '👤',
                'description' => 'Votre compte, votre messagerie, vos notifications.',
                'cache' => true,
                'liens' => [
                    ['Mon dossier', 'compte.dossier', [], 'Bulletins de paie, congés, avances', 'bulletin paie salaire congé avance dossier', ['compte.dossier', 'compte.bulletin'], null],
                    ['Mon compte', 'compte.index', [], 'Photo, mot de passe, rôles et permissions', 'compte profil mot de passe photo', ['compte.*'], null],
                    ['Chat', 'messagerie.index', [], 'Messages entre agents', 'message chat écrire', ['messagerie.*'], null],
                    ['Notifications', 'notifications.index', [], 'Résultats prêts, alertes', 'notification alerte', ['notifications.*'], null],
                    ['Apparence', 'apparence.index', [], 'Thème de l\'écran', 'thème couleur apparence', ['apparence.*'], null],
                    ['Assistant', 'assistant.index', [], 'Aide intégrée, sans Internet', 'assistant aide ia question', ['assistant.*'], null],
                ],
            ],
        ];
    }

    /**
     * Le nom de route qui situe l'écran courant dans le menu.
     *
     * Laboratoire et imagerie partagent les routes labo.* : une fiche
     * d'examen d'imagerie se rattache à l'Imagerie, pas au Laboratoire.
     */
    public static function routeCourante(): ?string
    {
        $nom = request()->route()?->getName();
        if ($nom && str_starts_with($nom, 'labo.')) {
            $examen = request()->route('examen');
            $domaine = is_object($examen) ? $examen->domaine : request()->query('domaine');
            if ($domaine === 'imagerie') {
                return 'labo-imagerie.'.substr($nom, 5);
            }
        }

        return $nom;
    }

    /** L'agent peut-il ouvrir ce lien ? */
    public static function autorise(?User $user, array $lien): bool
    {
        if (! $user) {
            return false;
        }
        $regle = $lien[6] ?? null;
        if ($regle === null || $user->hasAnyRole(['super_admin', 'directeur'])) {
            return true;
        }
        if (is_string($regle) && str_starts_with($regle, 'roles:')) {
            return $user->hasAnyRole(explode(',', substr($regle, 6)));
        }

        return collect((array) $regle)->contains(fn ($d) => $user->can($d));
    }

    /**
     * Rubriques visibles pour l'agent, avec leurs liens accessibles.
     *
     * @return array<string, array{libelle: string, icone: string, description: string, cache: bool, liens: array<int, object>}>
     */
    public static function pour(?User $user): array
    {
        $resultat = [];
        $courante = self::routeCourante();
        // Un écran n'allume qu'un lien : le premier qui le revendique.
        $lienCourant = self::rattachement($courante)['lien'] ?? null;
        foreach (self::definition() as $cle => $rubrique) {
            $liens = collect($rubrique['liens'])
                ->filter(fn ($l) => Route::has($l[1]) && self::autorise($user, $l))
                ->map(fn ($l) => (object) [
                    'libelle' => $l[0], 'route' => $l[1], 'url' => route($l[1], $l[2]),
                    'description' => $l[3], 'mots' => $l[4], 'motifs' => $l[5],
                    'actif' => $lienCourant === $l[0] && \Illuminate\Support\Str::is($l[5], $courante),
                ])->values()->all();
            if ($liens !== []) {
                $resultat[$cle] = [
                    'libelle' => $rubrique['libelle'], 'icone' => $rubrique['icone'],
                    'description' => $rubrique['description'], 'cache' => $rubrique['cache'] ?? false,
                    'liens' => $liens,
                ];
            }
        }

        return $resultat;
    }

    /**
     * La rubrique et le lien auxquels une route se rattache — sans tenir
     * compte des droits : le fil d'Ariane dit où l'on est.
     *
     * @return array{cle: string, rubrique: string, lien: ?string, url_lien: ?string}|null
     */
    public static function rattachement(?string $route): ?array
    {
        if (! $route) {
            return null;
        }
        foreach (self::definition() as $cle => $rubrique) {
            foreach ($rubrique['liens'] as $l) {
                foreach ($l[5] as $motif) {
                    if (\Illuminate\Support\Str::is($motif, $route)) {
                        return [
                            'cle' => $cle, 'rubrique' => $rubrique['libelle'],
                            'lien' => $l[0], 'url_lien' => Route::has($l[1]) ? route($l[1], $l[2]) : null,
                            'route_lien' => $l[1],
                        ];
                    }
                }
            }
        }

        return null;
    }
}
