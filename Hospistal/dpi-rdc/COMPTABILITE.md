# Comptabilité, trésorerie, personnel et paie

Tout se trouve dans la rubrique **📒 Comptabilité** du menu.

## Installation

L'application tourne dans Docker : les commandes se lancent depuis le dossier `dpi-rdc` du poste.

**1. Sauvegarder la base.** *Administration › Maintenance › Sauvegarder maintenant*. Le fichier `dpi_<ESTABLISHMENT_CODE>_<date>_<heure>.dump` arrive dans `storage/app/sauvegardes`. Le copier sur un autre support, et garder avec lui la ligne `APP_KEY` du `.env` : sans elle, les données chiffrées des patients restent illisibles.

**2. Mettre à jour.**

```bash
git pull origin main
docker compose up -d --force-recreate
docker compose exec app php artisan migrate --force
docker compose exec app php artisan optimize:clear
```

La migration crée les tables, les catégories d'agents, le plan de comptes, et les rôles *Comptable* et *Gestionnaire du personnel*. Elle n'efface aucune donnée.

## Mise en route

1. **Gestion financière › Trésorerie** : saisir le solde de départ de la caisse, de la banque et du mobile money.
2. **Personnel** : « Ouvrir leurs fiches » crée une fiche pour chaque compte existant ; corriger la catégorie proposée.
3. **Personnel › Catégories et barèmes** : fixer le salaire et les primes de chaque catégorie. Rien n'est prérempli : ces montants appartiennent à l'hôpital.
4. **Paie › Taux et cotisations** : comparer CNSS, IPR, INPP et ONEM aux textes en vigueur, puis cocher la confirmation. **Aucune paie ne se valide avant.**
5. **Budget** : saisir le montant prévu par rubrique et les objectifs de production.

## Où lire quoi

| Question | Écran |
|---|---|
| Combien avons-nous produit, et pour qui ? | Production — par service, prestation, payeur, médecin, mois, jour |
| Que doivent les patients au titre du ticket modérateur ? Les assurances ? | Créances échues |
| Qui est en retard, depuis combien de jours ? | Créances échues, puis le nom du patient ou de l'assurance |
| Que devons-nous aux fournisseurs ? | Dettes fournisseurs |
| Le budget tient-il ? Où part l'argent ? | Budget |
| Aurons-nous de quoi payer dans trois mois ? | Trésorerie à venir |
| Combien coûte chaque catégorie d'agents ? | Paie, puis le mois |
| Journal, grand livre, balance, résultat, bilan | Livres comptables |

## Règles

**Production.** Ce qui est facturé, net des avoirs et remises, à la date de la facture. Une facture en dollars compte au taux de son émission.

**Trois débiteurs.** *Ticket modérateur* : la part d'un patient assuré. *Patients payants* : la facture d'un patient sans assurance. *Assurances* : ce qui est sur bordereau, plus ce qui n'a pas encore été facturé.

**Échu.** Pour un patient, dès la facture (délai réglable). Pour une assurance, au terme du contrat, compté depuis le dépôt du bordereau. Le *risque de perte* applique un pourcentage par ancienneté, réglable au bas de l'écran.

**Budget.** Une dépense approuvée consomme le budget avant d'être payée. Au-delà du disponible, l'approbation demande un motif, qui reste écrit sur la dépense.

**Paie.** Celui qui prépare ne valide pas. La validation crée les dépenses à payer : une par catégorie et mode de paiement, plus la CNSS, l'IPR, l'INPP et l'ONEM. Une paie validée se rouvre tant que rien n'en est payé. Les avances se reprennent d'elles-mêmes sur les bulletins suivants.

**Livres.** Les écritures se déduisent des factures, encaissements, dépenses, réceptions et paies. Elles se recalculent chaque nuit à 1 h 30 si le conteneur `scheduler` est allumé, ou à tout moment par le bouton « Mettre à jour » (`docker compose exec app php artisan dpi:comptabiliser`). La clôture du mois les fige ; ensuite une erreur se corrige par une écriture inverse.

**Contrôles.** L'écran *Livres comptables › Contrôles* compare les livres à la caisse, aux créances, au dépôt et à la paie. Tout écart s'y voit.

## Rôles

| Rôle | Peut |
|---|---|
| Comptable | tout lire, tenir les livres, saisir les dépenses, préparer la paie |
| Gestionnaire du personnel | tenir les fiches, décider des congés, préparer la paie |
| Directeur | tout lire, approuver les dépenses, valider la paie et les avances, clôturer |
| Tout agent | voir ses bulletins, demander un congé ou une avance dans *Mon dossier* |

## À faire vérifier par un comptable

- Les **taux de la paie** : ceux proposés sont des valeurs de départ, à confirmer auprès de la CNSS, de la DGI, de l'INPP et de l'ONEM.
- Le **plan de comptes** suit la logique du SYSCOHADA ; numéros et correspondances se modifient dans *Plan de comptes*.
- Les achats de médicaments sont comptés en charge à la réception : en fin d'année, passer l'écriture de variation de stock.
- Les états servent la gestion de l'hôpital ; ils ne remplacent pas les états financiers déposés à l'administration.
