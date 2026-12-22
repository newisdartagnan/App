<?php

namespace App\Support;

/**
 * Plan de comptes de départ et correspondances entre les gestes de
 * l'hôpital et la comptabilité.
 *
 * Référentiel SYSCOHADA révisé, réduit à ce qu'un hôpital manie. Le
 * comptable ajoute ses propres comptes et change les correspondances depuis
 * l'application : rien n'est figé ici, ce sont des valeurs de départ.
 */
class PlanComptable
{
    public const CLASSES = [
        1 => 'Ressources durables', 2 => 'Actif immobilisé', 3 => 'Stocks', 4 => 'Tiers',
        5 => 'Trésorerie', 6 => 'Charges', 7 => 'Produits', 8 => 'Autres charges et produits',
    ];

    public const JOURNAUX = [
        'VT' => 'Ventes de soins', 'AV' => 'Avoirs et remises', 'TR' => 'Trésorerie', 'AC' => 'Achats et charges',
        'PA' => 'Paie', 'AM' => 'Amortissements', 'OD' => 'Opérations diverses', 'AN' => 'À-nouveaux',
    ];

    public const COMPTES = [
        '1010' => 'Fonds de dotation ou capital', '1100' => 'Réserves', '1210' => 'Report à nouveau',
        '1310' => 'Résultat net de l\'exercice', '1410' => 'Subventions d\'investissement', '1620' => 'Emprunts',
        '2130' => 'Logiciels', '2210' => 'Terrains', '2310' => 'Bâtiments', '2410' => 'Matériel médical et technique',
        '2442' => 'Matériel informatique', '2444' => 'Mobilier', '2450' => 'Matériel de transport', '2480' => 'Autres matériels',
        '2813' => 'Amortissements des logiciels', '2831' => 'Amortissements des bâtiments',
        '2841' => 'Amortissements du matériel médical', '2842' => 'Amortissements du matériel informatique',
        '2844' => 'Amortissements du mobilier', '2845' => 'Amortissements du matériel de transport',
        '2848' => 'Amortissements des autres matériels',
        '3110' => 'Stocks de médicaments', '3310' => 'Stocks de fournitures et consommables',
        '4011' => 'Fournisseurs', '4012' => 'Autres créanciers de charges', '4111' => 'Patients payants',
        '4112' => 'Patients assurés — ticket modérateur', '4113' => 'Assurances et conventions',
        '4191' => 'Acomptes reçus des patients', '4210' => 'Personnel — avances versées',
        '4220' => 'Personnel — rémunérations dues', '4230' => 'Personnel — retenues pour compte de tiers',
        '4310' => 'CNSS', '4330' => 'INPP et ONEM', '4472' => 'État — impôt sur les rémunérations (IPR)',
        '4710' => 'Compte d\'attente', '4811' => 'Fournisseurs d\'investissements',
        '5210' => 'Banques', '5520' => 'Mobile money', '5710' => 'Caisse',
        '6010' => 'Achats de médicaments et intrants', '6020' => 'Achats de réactifs et consommables',
        '6051' => 'Eau', '6052' => 'Électricité et carburant', '6055' => 'Fournitures de bureau',
        '6180' => 'Transports et déplacements', '6240' => 'Entretien et réparations', '6280' => 'Télécommunications',
        '6380' => 'Autres charges externes', '6413' => 'Taxes sur salaires (INPP, ONEM)',
        '6510' => 'Pertes sur créances', '6580' => 'Charges diverses', '6611' => 'Salaires, primes et indemnités',
        '6640' => 'Charges sociales patronales', '6760' => 'Écarts de change', '6810' => 'Dotations aux amortissements',
        '7010' => 'Vente de médicaments', '7061' => 'Consultations', '7062' => 'Examens de laboratoire', '7063' => 'Imagerie',
        '7064' => 'Actes chirurgicaux', '7065' => 'Hospitalisation', '7066' => 'Diète', '7067' => 'Dialyse',
        '7068' => 'Transfusion', '7069' => 'Autres prestations', '7110' => 'Subventions d\'exploitation', '7580' => 'Produits divers',
        '8120' => 'Valeur comptable des biens sortis', '8220' => 'Produits des cessions de biens',
    ];

    /** Où tombe chaque geste. Le comptable peut changer ces réponses. */
    public const FLUX = [
        'patient_payant' => ['4111', 'Ce que doivent les patients qui paient tout'],
        'ticket_moderateur' => ['4112', 'Ticket modérateur dû par les patients assurés'],
        'assurance' => ['4113', 'Part due par les assurances et conventions'],
        'acompte_patient' => ['4191', 'Acomptes versés par les patients'],
        'vente_consultation' => ['7061', 'Production : consultations'],
        'vente_medicament' => ['7010', 'Production : médicaments'],
        'vente_examen_labo' => ['7062', 'Production : laboratoire'],
        'vente_imagerie' => ['7063', 'Production : imagerie'],
        'vente_acte_chirurgical' => ['7064', 'Production : actes chirurgicaux'],
        'vente_hospitalisation' => ['7065', 'Production : hospitalisation'],
        'vente_diete' => ['7066', 'Production : diète'],
        'vente_dialyse' => ['7067', 'Production : dialyse'],
        'vente_transfusion' => ['7068', 'Production : transfusion'],
        'vente_autre' => ['7069', 'Production : autres prestations'],
        'perte_creance' => ['6510', 'Rejets d\'assureurs abandonnés'],
        'tresorerie_caisse' => ['5710', 'Comptes de type caisse'],
        'tresorerie_banque' => ['5210', 'Comptes de type banque'],
        'tresorerie_mobile_money' => ['5520', 'Comptes de type mobile money'],
        'attente' => ['4710', 'Encaissement dont le mode ne mène à aucun compte de trésorerie'],
        'report' => ['1210', 'Soldes de départ'],
        'achat_stock' => ['6010', 'Réceptions du grand dépôt'],
        'don_recu' => ['7580', 'Dons reçus au grand dépôt'],
        'fournisseur' => ['4011', 'Dettes envers les fournisseurs du grand dépôt'],
        'charge_a_payer' => ['4012', 'Dépenses approuvées, pas encore payées'],
        'salaires' => ['6611', 'Salaires bruts'],
        'charges_sociales' => ['6640', 'CNSS à charge de l\'hôpital'],
        'taxes_salaires' => ['6413', 'INPP et ONEM'],
        'net_a_payer' => ['4220', 'Salaires nets dus aux agents'],
        'cnss' => ['4310', 'CNSS à verser'],
        'ipr' => ['4472', 'IPR à verser'],
        'inpp_onem' => ['4330', 'INPP et ONEM à verser'],
        'retenue_interne' => ['7580', 'Retenues sur salaire gardées par l\'hôpital'],
        'avance_salaire' => ['4210', 'Avances aux agents'],
        'retenue_tiers' => ['4230', 'Autres retenues sur salaires'],
        'amortissement' => ['6810', 'Dotations aux amortissements'],
        'sortie_bien' => ['8120', 'Biens sortis de l\'actif'],
        'charge_defaut' => ['6580', 'Dépense dont la rubrique n\'a pas de compte'],
        'change' => ['6760', 'Écarts de change sur les achats en devises'],
        'ecart' => ['6580', 'Écarts d\'arrondi'],
    ];

    /** Rubrique de dépense => compte de charge. */
    public const RUBRIQUES = [
        'SAL' => '6611', 'CHS' => '6640', 'MED' => '6010', 'LAB' => '6020', 'ENE' => '6052', 'EAU' => '6051',
        'COM' => '6280', 'FOU' => '6055', 'ENT' => '6240', 'TRA' => '6180', 'INV' => '2410', 'DIV' => '6580',
    ];

    public const NATURES = [
        'personnel' => '6611', 'achats_medicaux' => '6010', 'fonctionnement' => '6380',
        'entretien' => '6240', 'investissement' => '2410', 'autre' => '6580',
    ];

    /** Famille de bien => [libellé, compte d'actif, compte d'amortissement, durée usuelle en mois]. */
    public const BIENS = [
        'materiel_medical' => ['Matériel médical et technique', '2410', '2841', 60],
        'informatique' => ['Matériel informatique', '2442', '2842', 36],
        'mobilier' => ['Mobilier', '2444', '2844', 120],
        'vehicule' => ['Véhicules', '2450', '2845', 60],
        'batiment' => ['Bâtiments', '2310', '2831', 240],
        'logiciel' => ['Logiciels', '2130', '2813', 36],
        'terrain' => ['Terrains', '2210', null, 0],
        'autre' => ['Autres biens', '2480', '2848', 60],
    ];
}
