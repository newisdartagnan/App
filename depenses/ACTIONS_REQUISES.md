# Actions requises – Suivi des dépenses

Liste de ce qui ne peut être fait que par vous (comptes, clés, autorisations).
Cochez au fur et à mesure.

## 1. GitHub – publier l'application (une fois)

- [ ] Fusionner la branche `claude/suivi-depenses` dans `main`.
- [ ] *Settings* du dépôt `newisdartagnan/app` > *Pages* > *Source* :
      **GitHub Actions**.
- [ ] Onglet *Actions* > « Dépenses — publication de l'application » >
      *Run workflow*. L'application est ensuite à
      `https://newisdartagnan.github.io/app/`.

Le dépôt étant public, le code de l'application est visible de tous. Il ne
contient ni donnée ni secret : les bons restent dans votre Google Drive.

## 2. Google Sheets – importer le classeur

- [ ] drive.google.com > *Nouveau* > *Importer un fichier* >
      `Suivi des dépenses – Bons de commande 2027.xlsx`.
- [ ] L'ouvrir, puis *Fichier* > *Enregistrer au format Google Sheets*.
      Travailler uniquement dans cette copie.

## 3. Apps Script – attacher le script

- [ ] Dans le classeur : *Extensions* > *Apps Script*.
- [ ] Remplacer tout le contenu de `Code.gs` par `depenses/apps-script/Code.gs`.
- [ ] ⚙️ *Paramètres du projet* > cocher « Afficher le fichier manifeste
      appsscript.json », puis remplacer son contenu par
      `depenses/apps-script/appsscript.json`.
- [ ] ⚙️ *Paramètres du projet* > *Propriétés du script* > ajouter :
  - `CODE_APP` : un code d'accès à vous (8 caractères ou plus). C'est lui
    qu'on tape dans l'application.
  - la clé de l'IA, au choix (étape 4).
- [ ] Choisir `preparerClasseur` dans la liste, cliquer ▶ *Exécuter*, et
      autoriser l'accès (Paramètres avancés > Accéder au projet > Autoriser).

## 4. Clé de l'IA (lecture des photos) – une des deux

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

## 5. Déployer l'API

- [ ] *Déployer* > *Nouveau déploiement* > type **Application Web**,
      « Exécuter en tant que : **Moi** », « Accès : **Tout le monde** » > *Déployer*.
- [ ] Copier l'URL qui finit par `/exec`.

Après chaque modification de `Code.gs` : *Déployer* > *Gérer les déploiements* >
✏️ > *Version : Nouvelle version* > *Déployer* (l'URL reste la même).

## 6. Téléphone du directeur financier

- [ ] Chrome > `https://newisdartagnan.github.io/app/` > *Réglages* : coller
      l'URL `/exec` et le code `CODE_APP` > *Se connecter*.
- [ ] Saisir le budget du trimestre dans *Réglages*.
- [ ] Menu ⋮ > *Installer l'application*.
- [ ] (Facultatif) Fichier APK : voir `depenses/android/LISEZMOI.md`.

## À me transmettre si quelque chose bloque

- une capture de ☰ *Exécutions* dans Apps Script (ligne `doPost` en échec) ;
- le message affiché par l'application dans *Réglages* après *Se connecter*.

Ne m'envoyez jamais la clé de l'IA ni le code d'accès dans la conversation.
