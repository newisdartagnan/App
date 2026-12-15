# Suivi des dépenses – Bons de commande

Application mobile pour le directeur financier :

- **tableau de bord** : budget du trimestre, total engagé, solde, bons par
  statut, dépenses par fournisseur, par service et par ligne budgétaire ;
- **liste des bons** avec recherche, filtre par statut, détail des articles,
  photo du bon et changement de statut (En attente → Validé → Livré → Payé) ;
- **nouveau bon par photo** : on photographie le bon, une IA lit son contenu
  (fournisseur, date, montant, articles…), on vérifie, puis tout est écrit dans
  le classeur Google Sheets (feuilles Bons et Lignes) et la photo est rangée
  dans Google Drive ;
- **installable sur Android**, consultable hors connexion.

Pour la liste de ce qu'il reste à faire de votre côté : [ACTIONS_REQUISES.md](ACTIONS_REQUISES.md).

## Peut-on lire un bon directement depuis une photo ?

Oui. La photo est envoyée à un modèle d'IA capable de lire les documents
(Claude, ou Gemini de Google en option gratuite). Il renvoie les champs du bon,
déjà structurés. Points à savoir :

- les bons **imprimés** sont lus de façon fiable ; les parties **manuscrites**
  (visa, montants corrigés à la main) sont plus incertaines ;
- l'application n'enregistre jamais sans vérification : les champs lus sont
  présentés dans un formulaire modifiable ;
- elle contrôle d'elle-même que la somme des articles correspond au total, signale
  un doublon possible (même fournisseur, même montant) et convertit en USD un
  bon libellé en CDF ou en EUR avec le taux saisi.

## Architecture

```
Téléphone (application web installable, GitHub Pages)
        │  HTTPS, code d'accès
        ▼
Google Apps Script (attaché au classeur) ──► API de l'IA (lecture de la photo)
        │
        ├─► Google Sheets : feuilles Bons, Lignes, Synthèse
        └─► Google Drive  : dossier « Bons de commande – photos »
```

| Dossier | Contenu |
|---|---|
| `app/` | L'application (HTML, CSS, JavaScript, sans outil de construction). Publiée par `.github/workflows/depenses-pages.yml`. |
| `apps-script/Code.gs` | Le script à coller dans le classeur : API, lecture IA, écriture. |
| `apps-script/appsscript.json` | Le manifeste du script (fuseau Africa/Kinshasa, autorisations). |
| `android/LISEZMOI.md` | Installer l'application, ou en tirer un APK. |

Aucune clé ni aucun code d'accès n'est dans ce dépôt : ils sont rangés dans les
propriétés du script Google.

## Le classeur

Le script garde la structure du fichier *Suivi des dépenses – Bons de commande 2027* :

- **Bons** : budget en B1, totaux en B2/B3, en-têtes en ligne 5, un bon par
  ligne à partir de la ligne 6 (A à K). « Préparer le classeur » ajoute trois
  colonnes : L *Photo du bon* (lien Drive), M *Saisi le*, N *N° sur le document*.
- **Lignes** : un article par ligne, le prix total reste la formule `=C*D`.
- **Synthèse** : remplacée par des formules automatiques (les nouveaux
  fournisseurs apparaissent tout seuls), plus les totaux par statut et par
  ligne budgétaire, et le contrôle Bons = Lignes.
- Les numéros sont attribués à la suite : BC-04, BC-05…

Le « total engagé » suit la règle de la cellule B2 : les bons « En attente »
et « Annulé » n'en font pas partie.

## Installation

Voir [ACTIONS_REQUISES.md](ACTIONS_REQUISES.md), étapes 1 à 6.

## Essai sans rien installer

Ouvrir l'application puis **Réglages > Essayer avec des données fictives**.
