# Actions requises – Suivi des dépenses

Liste de ce qui ne peut être fait que par vous (comptes, clés, autorisations).
Cochez au fur et à mesure.

## 0. Version à essayer : application privée dans Claude (recommandé)

L'application « Dépenses – Bons de commande » est une page privée dans Claude
(visible de vous seul). Elle lit et écrit directement dans le classeur Google
ci-dessous grâce à vos connecteurs Google Sheets et Google Drive, et lit les
photos des bons avec Claude : pas de script Apps Script, pas de clé d'IA, pas de
publication. Les étapes 3 à 6 ne concernent que la version web autonome.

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
- [ ] Choisir `afficherConfiguration` dans la liste, cliquer ▶ *Exécuter*, et
      autoriser l'accès (Paramètres avancés > Accéder au projet > Autoriser).
      Le classeur étant déjà préparé, `preparerClasseur` n'est plus
      nécessaire (on peut le relancer sans risque).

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
