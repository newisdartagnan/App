# Passage des données dans le Drive du directeur financier

**Objectif**
- **Chez Bruno** : le classeur et les photos des bons.
  Il en est propriétaire.
- **Chez vous** : l'application, c'est-à-dire le projet Apps Script, la clé de
  lecture des bons et le code d'accès. Vous la faites évoluer sans rien demander
  à Bruno.
- **Accès des deux côtés** : Bruno vous partage son classeur et son dossier en
  Éditeur. Vous les voyez donc aussi dans votre Drive, et vous pouvez tester les
  améliorations.
- **Compte utilisé** : l'application agit avec le compte Google de la personne
  qui l'utilise. Les bons et photos envoyés par Bruno sont à son nom, dans son
  Drive.

Votre classeur actuel n'est pas modifié. Il reste dans votre Drive comme
archive, ou comme copie de test.

Durée : environ 30 minutes en tout. Faites-le sur ordinateur, sauf la partie C.

---

## A. Bruno, sur ordinateur (5 minutes)

- [ ] Ouvrir le classeur actuel « Suivi des dépenses – Bons de commande 2027 ».
- [ ] *Fichier* › *Créer une copie*.
  - Nom : `Suivi des dépenses – Bons de commande 2027`.
  - Dossier : *Mon Drive*.
  - Ne **pas** cocher « Partager avec les mêmes personnes ».
  - Cliquer sur *Créer une copie*.

  La copie contient aussi une copie du script, sans clé ni code. Elle ne sert
  à rien et peut être ignorée.
- [ ] Dans son Drive : *Nouveau* › *Nouveau dossier* › `Bons de commande – photos`.
- [ ] Partager **la copie du classeur** avec votre adresse Gmail : *Partager*,
  rôle **Éditeur**.
- [ ] Partager **le dossier** avec votre adresse Gmail, rôle **Éditeur**.
- [ ] Vous envoyer les deux liens, celui du classeur et celui du dossier.

## B. Vous, sur ordinateur (15 minutes)

### B1. Créer le projet de l'application
- [ ] Aller sur https://script.google.com › *Nouveau projet*.
  Le renommer `Dépenses – application` (clic sur « Projet sans titre »).
- [ ] ⚙️ *Paramètres du projet* : cocher « Afficher le fichier manifeste
  appsscript.json dans l'éditeur ».
- [ ] Revenir à l'éditeur (icône **< >**) et coller les 3 fichiers. Pour chacun :
  ouvrir le lien, Ctrl+A, Ctrl+C, puis dans l'éditeur Ctrl+A, Ctrl+V.
  - `appsscript.json` (existe déjà, ne pas le créer) :
    https://raw.githubusercontent.com/newisdartagnan/app/main/depenses/apps-script/appsscript.json
  - `Code.gs` (existe déjà) :
    https://raw.githubusercontent.com/newisdartagnan/app/main/depenses/apps-script/Code.gs
  - `Index` : *+* › *HTML* › nommer `Index`, puis coller
    https://raw.githubusercontent.com/newisdartagnan/app/main/depenses/apps-script/Index.html
    Vérifier que le fichier se termine par `</html>`.
- [ ] Enregistrer (Ctrl+S).

### B2. Propriétés du script
⚙️ *Paramètres du projet* › *Propriétés du script*. Ajoutez :

| Propriété | Valeur |
|---|---|
| `CODE_APP` | **le même code qu'aujourd'hui** : Bruno n'aura rien à changer |
| `GEMINI_API_KEY` | votre clé actuelle (à recopier depuis l'ancien projet : votre classeur › *Extensions* › *Apps Script* › ⚙️) |
| `GEMINI_MODELE` | `gemini-3.5-flash-lite` |
| `CLASSEUR_ID` | dans le lien du classeur de Bruno, la partie entre `/d/` et `/edit` |
| `DOSSIER_PHOTOS_ID` | dans le lien du dossier de Bruno, la partie après `/folders/` (sans `?usp=…`) |

- [ ] *Enregistrer les propriétés du script*.

### B3. Vérifier
- [ ] En haut de l'éditeur, choisir la fonction **`afficherConfiguration`**, puis ▶ *Exécuter*.
  - La première fois, Google demande une autorisation : *Paramètres avancés* ›
    *Accéder à Dépenses – application (non sécurisé)* › *Autoriser*.
- [ ] Dans le journal, vérifier que :
  - la ligne *Classeur* affiche le nom et le lien **du classeur de Bruno** ;
  - la ligne *Dossier photos* affiche **le dossier de Bruno** ;
  - aucune ligne ne commence par ⚠️.

### B4. Déployer
- [ ] *Déployer* › *Nouveau déploiement* › ⚙️ *Application Web*. Régler :
  - **Exécuter en tant que** : *Utilisateur accédant à l'application Web* ;
  - **Qui a accès** : *Toute personne disposant d'un compte Google*.
- [ ] *Déployer*, puis copier l'**URL de l'application Web**, celle qui se
  termine par `/exec`.
- [ ] Ouvrir cette URL vous-même et autoriser.
  - Le code d'accès doit ouvrir le tableau de bord avec les bons du classeur de
    Bruno.
  - Dans *Réglages*, la section *Le classeur* indique votre compte.
- [ ] Envoyer l'URL à Bruno.

## C. Bruno, sur son téléphone (5 minutes)

- [ ] Dans Chrome, vérifier que le compte connecté est **son adresse Gmail**
  (photo de profil en haut à droite). Si plusieurs comptes Google sont connectés
  dans Chrome, Google mélange parfois les comptes : il vaut mieux n'avoir que le
  sien.
- [ ] Supprimer l'ancienne icône « Dépenses » de l'écran d'accueil (appui long ›
  *Supprimer*).
- [ ] Ouvrir le nouveau lien. Google demande une autorisation :
  - choisir son compte ;
  - *Paramètres avancés* › *Accéder à Dépenses – application (non sécurisé)* ›
    *Autoriser*.

  L'avertissement vient de ce que l'outil est interne, non publié par Google.
- [ ] Saisir le code d'accès habituel.
- [ ] ⋮ › *Ajouter à l'écran d'accueil* › *Ajouter*.
- [ ] Test : photographier un bon, l'enregistrer, puis vérifier :
  - qu'il apparaît dans **son** classeur ;
  - que la photo est dans **son** dossier ;
  - qu'il en est propriétaire (clic droit › *Informations*).

## D. Vous, une fois le test réussi

- [ ] Ancien projet (votre classeur › *Extensions* › *Apps Script*) :
  - *Déployer* › *Gérer les déploiements* › *Archiver*. L'ancien lien ne
    fonctionne plus.
  - Dans ⚙️ › *Propriétés du script*, supprimer `GEMINI_API_KEY` et `CODE_APP`.
- [ ] Pour retrouver les fichiers de Bruno dans votre Drive : *Partagés avec moi*
  › clic droit sur le classeur, puis sur le dossier › *Organiser* › *Ajouter un
  raccourci*.
- [ ] Dites à Claude :
  - si Bruno doit perdre l'accès à **votre** ancien classeur et à votre ancien
    dossier, pour éviter de confondre les deux classeurs ;
  - les liens du classeur et du dossier de Bruno, pour faire pointer votre
    version dans Claude vers ses données.

---

## Ensuite : les améliorations de l'application

- **Côté application** : Claude modifie le code sur GitHub. Vous recollez les
  fichiers dans **votre** projet `Dépenses – application`, puis vous publiez :
  *Déployer* › *Gérer les déploiements* › ✏️ › *Nouvelle version* › *Déployer*.
  Le lien ne change pas et Bruno n'a rien à faire.
- **Côté classeur** : Bruno peut modifier son classeur librement, par exemple
  le taux EUR/FC, le budget ou les corrections. Deux règles :
  - ne pas insérer ni supprimer de cellules au-dessus de la ligne 6 ;
  - ne pas renommer les feuilles *Bons*, *Lignes* et *Synthèse*.
- **Si Bruno doit aussi modifier le code** : partagez-lui le projet sur
  script.google.com (*Partager*, Éditeur). Il verra alors aussi la clé Gemini et
  le code d'accès, rangés dans les propriétés.
- **Pour tester sans toucher aux vraies données** : ne changez pas `CLASSEUR_ID`
  dans le projet de Bruno, car le changement s'applique tout de suite à
  l'application de Bruno. Créez plutôt un second projet `Dépenses – test`, avec
  les mêmes fichiers et, dans `CLASSEUR_ID` et `DOSSIER_PHOTOS_ID`, votre
  ancien classeur et votre ancien dossier.
