/* Données fictives du mode démonstration (aucune donnée réelle). */
window.DEMO = {
  budget: 60000,
  statuts: ['En attente', 'Validé', 'Livré', 'Payé', 'Annulé'],
  bons: [
    { numero: 'BC-01', date: '2027-01-06', fournisseur: 'Pharma Plus', montant: 7250, statut: 'Payé', date_validation: '2027-01-07', ligne_budgetaire: '1242', demandeur: 'Dr A. Mbala', service: 'Laboratoire', objet: 'Réactifs de biochimie', remarques: '', photo: '', numero_document: 'PP-2027-014' },
    { numero: 'BC-02', date: '2027-01-09', fournisseur: 'Bureau Express', montant: 1840.5, statut: 'Livré', date_validation: '2027-01-10', ligne_budgetaire: '1232', demandeur: 'M. K. Lukusa', service: 'Administration', objet: 'Cartouches et papier', remarques: '', photo: '', numero_document: '' },
    { numero: 'BC-03', date: '2027-01-14', fournisseur: 'MédiEquip', montant: 12600, statut: 'Validé', date_validation: '2027-01-16', ligne_budgetaire: '2210', demandeur: 'Dr S. Ilunga', service: 'Bloc opératoire', objet: 'Lampe scialytique LED', remarques: '', photo: '', numero_document: 'ME/0451' },
    { numero: 'BC-04', date: '2027-01-20', fournisseur: 'Pharma Plus', montant: 3980, statut: 'En attente', date_validation: '', ligne_budgetaire: '1242', demandeur: 'Dr A. Mbala', service: 'Laboratoire', objet: 'Contrôles qualité', remarques: '', photo: '', numero_document: '' },
    { numero: 'BC-05', date: '2027-01-22', fournisseur: 'Nettoyage Pro', montant: 960, statut: 'En attente', date_validation: '', ligne_budgetaire: '1251', demandeur: 'Mme N. Tshala', service: 'Hygiène', objet: 'Détergents et désinfectants', remarques: '', photo: '', numero_document: '' },
    { numero: 'BC-06', date: '2027-01-23', fournisseur: 'Bureau Express', montant: 420, statut: 'Annulé', date_validation: '', ligne_budgetaire: '1232', demandeur: 'M. K. Lukusa', service: 'Administration', objet: 'Classeurs (doublon)', remarques: 'Doublon du BC-02', photo: '', numero_document: '' }
  ],
  lignes: [
    { numero: 'BC-01', designation: 'Glucose 500T', qte: 5, prix_unitaire: 450, prix_total: 2250, fournisseur: 'Pharma Plus', reference: 'GL500', conditionnement: 'BTE' },
    { numero: 'BC-01', designation: 'Créatinine 300T', qte: 5, prix_unitaire: 1000, prix_total: 5000, fournisseur: 'Pharma Plus', reference: 'CR300', conditionnement: 'BTE' },
    { numero: 'BC-02', designation: 'Cartouche toner noir', qte: 12, prix_unitaire: 120, prix_total: 1440, fournisseur: 'Bureau Express', reference: '', conditionnement: 'PCE' },
    { numero: 'BC-02', designation: 'Rame papier A4', qte: 50, prix_unitaire: 8.01, prix_total: 400.5, fournisseur: 'Bureau Express', reference: '', conditionnement: 'Rame' },
    { numero: 'BC-03', designation: 'Lampe scialytique LED double coupole', qte: 1, prix_unitaire: 12600, prix_total: 12600, fournisseur: 'MédiEquip', reference: 'SC-LED2', conditionnement: 'PCE' },
    { numero: 'BC-04', designation: 'Contrôle normal / pathologique', qte: 4, prix_unitaire: 995, prix_total: 3980, fournisseur: 'Pharma Plus', reference: 'CQ-NP', conditionnement: 'BTE' },
    { numero: 'BC-05', designation: 'Détergent désinfectant 5L', qte: 24, prix_unitaire: 40, prix_total: 960, fournisseur: 'Nettoyage Pro', reference: '', conditionnement: 'Bidon' },
    { numero: 'BC-06', designation: 'Classeurs à levier', qte: 60, prix_unitaire: 7, prix_total: 420, fournisseur: 'Bureau Express', reference: '', conditionnement: 'PCE' }
  ],
  lecture: {
    numero_document: 'MS-778', date: '2027-01-27', fournisseur: 'MédiStock', montant_total: 2315, devise: 'USD',
    ligne_budgetaire: '1242', demandeur: 'Dr A. Mbala', service: 'Laboratoire', objet: 'Tubes et aiguilles de prélèvement',
    date_validation: '', remarques: 'Exemple fictif (mode démonstration).', lisibilite: 'bonne',
    lignes: [
      { designation: 'Tubes EDTA 4 ml (100)', qte: 20, prix_unitaire: 38, prix_total: 760, reference: 'EDTA4', conditionnement: 'BTE' },
      { designation: 'Aiguilles 21G (100)', qte: 25, prix_unitaire: 22.2, prix_total: 555, reference: 'AG21', conditionnement: 'BTE' },
      { designation: 'Garrots réutilisables', qte: 50, prix_unitaire: 20, prix_total: 1000, reference: '', conditionnement: 'PCE' }
    ],
    controle: { somme_lignes: 2315, ecart: 0 }
  }
};
