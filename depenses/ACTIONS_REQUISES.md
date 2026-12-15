# Actions requises – Suivi des dépenses

Liste de ce qui ne peut être fait que par vous (comptes, clés, autorisations).
Cochez au fur et à mesure.

> **En cours : passage des données dans le Drive du directeur financier.**
> Suivre [MIGRATION_DRIVE_DAF.md](MIGRATION_DRIVE_DAF.md). Ce guide remplace
> l'étape 3 ci-dessous : nouveau projet Apps Script indépendant, application
> qui agit avec le compte de chaque utilisateur.

## 0. Votre version : application privée dans Claude

L'application « Dépenses – Bons de commande » est une page privée dans Claude
(visible de vous seul). Elle lit et écrit directement dans le classeur Google
ci-dessous grâce à vos connecteurs Google Sheets et Google Drive, et lit les
photos des bons avec Claude : pas de script Apps Script, pas de clé d'IA, pas de
publication. L'étape 3 concerne la version du directeur financier.

- [ ] L'ouvrir et autoriser Google Sheets, Google Drive et la lecture d'images
      quand Claude le demande.
- [ ] Saisir le budget du trimestre (Réglages).
- [ ] Sur ordinateur : Réglages > Installer (application Claude pour ordinateur).

## 1. Publication GitHub Pages : abandonnée

La publication automatique a été retirée (15/12/2026) : l'application reste privée.

## 2. Google Sheets – le classeur (fait)

- [x] Classeur « Suivi des dépenses – Bons de commande 2027 » créé dans votre
      Drive, au format Google Sheets, avec les 3 bons et les 20 articles du
      fichier Excel, les colonnes Photo / Saisi le / N° sur le document, la
      liste des statuts et la Synthèse automatique. Total contrôlé :
      21 916,98 USD, écart Bons/Lignes nul.
- [x] Dossier Drive « Bons de commande – photos » créé.
- [ ] Saisir le budget du trimestre en B1 de la feuille Bons (ou depuis
      l'application, dans *Réglages*).

## 3. Application du directeur financier (sur son téléphone, sans Claude)

L'application est servie par **votre** compte Google (Apps Script) : le
classeur, les photos et l'application restent chez vous. Le directeur ouvre une
adresse Google sur son téléphone, saisit un code, et ajoute l'icône à son écran
d'accueil. Pas de compte Claude, pas de site public, pas d'APK.

### 3a. Coller le script (une fois, environ 10 minutes)

- [ ] Ouvrir le classeur « Suivi des dépenses – Bons de commande 2027 » >
      *Extensions* > *Apps Script*.
- [ ] Fichier `Code.gs` : tout effacer, puis coller
      [Code.gs](https://raw.githubusercontent.com/newisdartagnan/app/main/depenses/apps-script/Code.gs)
      (ouvrir le lien, Ctrl+A, Ctrl+C).
- [ ] *+* (à côté de « Fichiers ») > *HTML* > nommer **Index** (sans .html).
      Tout effacer, puis coller
      [Index.html](https://raw.githubusercontent.com/newisdartagnan/app/main/depenses/apps-script/Index.html).
- [ ] ⚙️ *Paramètres du projet* > cocher « Afficher le fichier manifeste
      appsscript.json ». Revenir à l'éditeur, ouvrir `appsscript.json` et coller
      [appsscript.json](https://raw.githubusercontent.com/newisdartagnan/app/main/depenses/apps-script/appsscript.json).
      ⚠️ Ne **pas** le créer avec *+* > *Script* : l'éditeur ajouterait `.gs`
      (`appsscript.json.gs`). Ce fichier existe déjà, il est seulement caché tant
      que la case n'est pas cochée. Si un `appsscript.json.gs` a été créé, le
      supprimer (⋮ > Supprimer).
- [ ] Enregistrer (Ctrl+S).

### 3b. Code d'accès et lecture des photos

- [ ] ⚙️ *Paramètres du projet* > *Propriétés du script* > ajouter :
  - `CODE_APP` : le code que vous donnerez au directeur (8 caractères ou plus).
    Après 10 codes faux, l'accès se bloque 15 minutes.
  - `GEMINI_API_KEY` : clé gratuite créée sur aistudio.google.com > *Get API key*,
    avec votre compte Google. (Ou `ANTHROPIC_API_KEY`, payante, si vous préférez
    Claude.) Le directeur n'utilisant pas Claude, une de ces deux clés est
    nécessaire pour lire les photos automatiquement ; sans clé, il remplit les
    champs à la main.
- [ ] Dans la liste à côté de ▶, choisir `afficherConfiguration` > *Exécuter* >
      autoriser l'accès (*Paramètres avancés* > *Accéder au projet* > *Autoriser*).
- [ ] Test : déposer une photo de bon dans le dossier « Bons de commande –
      photos », puis exécuter `testerIA`.

### 3c. Mettre l'application en service

- [ ] *Déployer* > *Nouveau déploiement* > ⚙️ *Application Web* :
      « Exécuter en tant que : **Moi** », « Qui peut accéder : **Tout le monde** » >
      *Déployer*. Copier l'URL qui finit par `/exec`.
- [ ] L'ouvrir vous-même, saisir le code : le tableau de bord doit s'afficher.

Après toute modification du script : *Déployer* > *Gérer les déploiements* > ✏️ >
*Version : Nouvelle version* > *Déployer* (l'adresse ne change pas).

### 3d. Sur le téléphone du directeur

- [ ] Lui envoyer l'adresse `/exec` et, séparément, le code.
- [ ] Dans **Chrome** : ouvrir l'adresse, saisir le code > *Se connecter*.
- [ ] Menu ⋮ > *Ajouter à l'écran d'accueil*. L'icône « Dépenses » apparaît
      parmi ses applications.
- [ ] Nouveau bon : *Prendre une photo* ouvre l'appareil photo.

Le directeur n'a accès qu'à ce que montre l'application : il ne voit ni votre
Drive ni le classeur lui-même (à moins que vous ne le partagiez avec lui).

## 4. (Détail) Clé de l'IA – une des deux

- **Claude** (recommandé pour les bons difficiles) : compte sur
  console.anthropic.com > *API Keys* > *Create key*. Propriété
  `ANTHROPIC_API_KEY`. Paiement à l'usage : quelques centimes de dollar par bon.
- **Gemini** (gratuit, avec limites quotidiennes) : aistudio.google.com >
  *Get API key*. Propriété `GEMINI_API_KEY`.

Si les deux clés sont présentes, Claude est utilisé. Pour forcer le choix,
ajoutez la propriété `IA` = `claude` ou `gemini`.

- [ ] Test : déposer une photo de bon dans le dossier Drive
      « Bons de commande – photos » (créé à l'étape 3), puis exécuter `testerIA`.
      Le journal affiche ce que l'IA a lu.

## À me transmettre si quelque chose bloque

- une capture de ☰ *Exécutions* dans Apps Script (ligne `doPost` en échec) ;
- le message affiché par l'application dans *Réglages* après *Se connecter*.

Ne m'envoyez jamais la clé de l'IA ni le code d'accès dans la conversation.
