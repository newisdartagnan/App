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
4. **Personnel › Classification** : compléter la grille (M1, M2, M3 sont créés, sans montant), puis cocher les agents dans la liste pour les classer.
5. **Paie › Taux et réglages** : comparer CNSS, IPR, INPP et ONEM aux textes en vigueur, puis cocher la confirmation. **Aucune paie ne se valide avant.** Choisir aussi la monnaie des bulletins et l'arrondi du net.
6. **Budget** : saisir le montant prévu par rubrique et les objectifs de production.

## Envoyer les bulletins par courriel

Sans réglage, les bulletins s'impriment et se téléchargent en PDF, mais rien ne part. Pour les envoyer, compléter le fichier `.env` avec les accès donnés par la messagerie de l'hôpital :

```
MAIL_MAILER=smtp
MAIL_HOST=smtp.votre-messagerie.cd
MAIL_PORT=587
MAIL_USERNAME=paie@votre-hopital.cd
MAIL_PASSWORD=le-mot-de-passe
MAIL_FROM_ADDRESS=paie@votre-hopital.cd
MAIL_FROM_NAME="Nom de l'hôpital"
```

Puis relancer l'application :

```bash
docker compose up -d --force-recreate
```

*Paie › Taux et réglages* propose alors un message d'essai. Avec Gmail, il faut un « mot de passe d'application », pas celui du compte.

L'envoi se fait depuis une paie validée, à l'adresse notée sur la fiche de l'agent. Le message ne cite aucun montant : le bulletin est joint en PDF. Un envoi raté est réessayé pendant environ quatre heures, puis signalé en rouge. C'est le conteneur `horizon` qui envoie : s'il est éteint, les bulletins restent « en cours d'envoi ».

## Où lire quoi

| Question | Écran |
|---|---|
| Combien avons-nous produit, et pour qui ? | Production — par service, prestation, payeur, médecin, mois, jour |
| Que doivent les patients au titre du ticket modérateur ? Les assurances ? | Créances échues |
| Qui est en retard, depuis combien de jours ? | Créances échues, puis le nom du patient ou de l'assurance |
| Que devons-nous aux fournisseurs ? | Dettes fournisseurs |
| Le budget tient-il ? Où part l'argent ? | Budget |
| Aurons-nous de quoi payer dans trois mois ? | Trésorerie à venir |
| Combien coûte chaque catégorie, chaque classification ? | Paie, puis le mois |
| Journal, grand livre, balance, résultat, bilan | Livres comptables |

## Règles

**Production.** Ce qui est facturé, net des avoirs et remises, à la date de la facture. Une facture en dollars compte au taux de son émission.

**Trois débiteurs.** *Ticket modérateur* : la part d'un patient assuré. *Patients payants* : la facture d'un patient sans assurance. *Assurances* : ce qui est sur bordereau, plus ce qui n'a pas encore été facturé.

**Échu.** Pour un patient, dès la facture (délai réglable). Pour une assurance, au terme du contrat, compté depuis le dépôt du bordereau. Le *risque de perte* applique un pourcentage par ancienneté, réglable au bas de l'écran.

**Budget.** Une dépense approuvée consomme le budget avant d'être payée. Au-delà du disponible, l'approbation demande un motif, qui reste écrit sur la dépense.

**Paie.** Celui qui prépare ne valide pas. La validation crée les dépenses à payer : une par catégorie, mode de paiement et monnaie, plus la CNSS, l'IPR, l'INPP et l'ONEM. Une paie validée se rouvre tant que rien n'en est payé. Les avances se reprennent d'elles-mêmes sur les bulletins suivants.

**Catégorie et classification.** La catégorie dit le métier, la classification le niveau. Pour le salaire comme pour chaque prime, ce qui est propre à l'agent passe d'abord, puis sa classification, puis sa catégorie. Le bulletin garde la classification du mois, même si l'agent change ensuite.

**Bulletin.** Le mois compte 26 jours (réglable). Un salaire au jour, un complément ou une annuité s'écrivent en temps × taux. Un agent peut être payé en dollars : les livres restent en francs, au taux figé le jour du calcul, écrit sur le bulletin. L'arrondi du net y figure aussi.

**Quinzaine.** *Paie › Avances*, nature « Quinzaine » : elle suit le circuit d'une avance et se reprend en une fois sur le bulletin.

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
