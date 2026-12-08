# Monkole — Activités et capacités, Diagnostics, Hospitalisés Evolucare (programmes hors connexion)

Trois programmes dans le même dossier, qui partagent `entrees` et `sorties` :

| À lancer | Exports à déposer dans `entrees` | Classeur produit dans `sorties` |
|---|---|---|
| `LANCER_MONKOLE.bat` | les six exports Visites / Actes / Hospi (GPS et Evolucare) | Activités et capacités |
| `LANCER_DIAGNOSTICS.bat` | `Diagnostic_GPS_…` et `Diagnostic_Evolucare_…` | Diagnostics et composition des familles |
| `LANCER_HOSPI_DIAG.bat` | `Visite_Evolucare_…` et `Hospi_Evolucare_…` (déjà parmi les six) | Hospitalisés Evolucare : un séjour par ligne, diagnostic à remplir |

Les huit exports peuvent rester ensemble dans `entrees` : chaque programme ne lit que les siens.

### Extractions en .csv (Evolucare, GPS) : conversion sans perte

Ne pas ouvrir les .csv dans Excel pour les enregistrer en .xlsx : Excel supprime les zéros en tête des numéros de dossier,
peut lire les dates au format américain, arrondit les grands nombres et transforme en formule un texte commençant par « = ».
À la place :

1. Déposer les extractions **.csv brutes d'Evolucare, sans les renommer**, dans le dossier **`entrees_csv`**.
2. Double-cliquer sur **`LANCER_CONVERSION_CSV.bat`** : les fichiers sont convertis, renommés et rangés dans **`entrees`** :

   | Extraction brute (.csv) | Fichier produit dans `entrees` |
   |---|---|
   | `Actes_diagnostic_webgyn_….csv` + `Actes_diagnostic_webcons_….csv` + `Actes_diagnostic_weburg_….csv` | `Diagnostic_Evolucare.xlsx` (les trois regroupés, colonne `Fichier_source` ajoutée) |
   | `ACTE_A_FACTURER_….csv` | `ActesND_Evolucare.xlsx` |
   | `Visite_Patient_….csv` | `Visite_Evolucare.xlsx` |
   | `patient_hospitalisé_JJMMAAAA` (une extraction automatique par jour, .csv ou .xlsx : déposer **toutes celles de la période voulue**) | `Hospi_Evolucare.xlsx` (extractions fusionnées) |

   **Hospitalisés** : l'extraction de 8 h ne donne que les patients présents ce matin-là. Toutes les extractions déposées
   sont fusionnées : un séjour (Num_Dossier + Date_Entree) vu plusieurs jours n'est gardé qu'une fois, avec les valeurs de
   l'extraction la plus récente (une sortie corrigée entre-temps est donc prise en compte). Trois colonnes sont ajoutées :
   `Premiere_extraction`, `Derniere_extraction`, `Nb_extractions`. Le rapport donne le nombre d'extractions, la première
   et la dernière date, les lignes lues et les séjours distincts, et signale un jour sans extraction.
   Dans les statistiques, **la disparition de la liste donne la sortie réelle** : un patient présent à 8 h le 17 et absent
   le 18 est sorti le 17 (compté sorti à 8 h, au plus tôt). Cette date remplace la `Date_Sortie` saisie dans Evolucare
   (les services n'utilisent pas la fonction de sortie), qui reste visible dans la base « Base hospitalisations ». Un
   patient encore présent à la dernière extraction est « en cours ». Pour un jour sans extraction, la sortie peut être
   datée un jour trop tôt.

   Les noms produits ne portent pas de période : **ajouter vous-même `_AAAAMMJJ-AAAAMMJJ`** à la fin
   (ex. `Visite_Evolucare_20261001-20261031.xlsx`) avant de lancer les statistiques. Les autres .csv (GPS…) gardent leur
   nom, en .xlsx.
3. Lancer ensuite `LANCER_MONKOLE.bat` ou `LANCER_DIAGNOSTICS.bat` comme d'habitude (les exports GPS restent à déposer
   dans `entrees` comme avant).

Si une colonne attendue par les programmes manque, le rapport la signale avec la liste des colonnes du fichier, et le
CSV reste dans `entrees_csv`. Pour un nom de colonne différent, ajouter une ligne dans la feuille **« Colonnes CSV »** de
`Referentiel_Monkole.xlsx` (ex. `Visite_Evolucare` | `Date_Visite` | `Date`), puis relancer la conversion. Le rapport
ne contient aucune donnée de patient (seulement des noms de fichiers et de colonnes) : il peut être envoyé pour
vérification.

La conversion reconnaît l'encodage (UTF-8 ou Windows) et le séparateur (`;`, `,`, tabulation). Elle garde chaque valeur à
l'identique : un nombre n'est converti que s'il se relit exactement (sinon il reste en texte, ex. `000123`), une date
seulement si elle est au format jour/mois/année (une colonne au format mois/jour reste en texte). Le classeur produit est
ensuite **relu et comparé au CSV cellule par cellule** : `entrees_csv/conversion_rapport.txt` donne pour chaque fichier
lignes, colonnes, encodage, séparateur et le contrôle « aucune perte ». Un CSV converti sans écart est rangé dans
`entrees_csv/convertis` ; en cas d'écart il reste en place et le rapport l'explique.

Pour convertir d'autres fichiers .csv, en dehors des statistiques, utiliser l'outil autonome
`outils/convertisseur_csv` (même conversion sans perte, sans renommage).

### Vos modifications du référentiel sont conservées

`Referentiel_Monkole.xlsx` et `Dictionnaire_Diagnostics.xlsx` sont vos fichiers de travail : les mises à jour du programme
(`git pull`) ne les modifient pas. Les corrections que vous y faites (noms de médecins, alias, lits…) sont gardées ; le
programme se contente d'y ajouter les nouveaux paramètres quand une version en introduit.

## Partie 1 — Activités et capacités

Ce programme reproduit, à partir des six exports GPS et Evolucare, le classeur
**« Activités et capacités »** dans la présentation de la *version retenue*
(`Monkole_Activites_Capacites_01-15_Septembre_2026_Version_retenue.xlsx`).
Il fonctionne sans Internet et sans Claude, et donne toujours le même résultat pour les mêmes fichiers.

## Installation (une seule fois)

1. Python est déjà installé sur l'ordinateur (Windows). Sinon : <https://www.python.org>, en cochant *Add Python to PATH*.
2. Lancer le programme depuis le dossier `outils\monkole_capacites` du dépôt `App` cloné sur l'ordinateur : ce dossier
   se met à jour avec `git pull` (voir ci-dessous). Une copie placée ailleurs ne serait pas mise à jour.
3. Au premier lancement, `LANCER_MONKOLE.bat` installe le module `openpyxl` (connexion Internet nécessaire **une seule fois**).
   Installation manuelle possible : `py -m pip install openpyxl`.

## Mettre à jour le programme (`git pull`)

Les modifications faites par Claude sont publiées sur GitHub, dans la branche `main` du dépôt `newisdartagnan/App`.
Pour les récupérer sur l'ordinateur :

1. Fermer les classeurs de ce dossier ouverts dans Excel.
2. Ouvrir une invite de commandes dans le dossier du dépôt `App` (dans l'Explorateur, taper `cmd` dans la barre
   d'adresse, puis Entrée).
3. Taper `git pull origin main`. Git liste les fichiers mis à jour ; `git log -1` affiche la dernière modification reçue.

Ne changent pas : les exports (`entrees`, `entrees_csv`), les classeurs produits (`sorties`) et l'historique
(`historique`), qui ne sont pas versionnés, ni vos corrections de `Referentiel_Monkole.xlsx` et
`Dictionnaire_Diagnostics.xlsx` (voir plus haut). Si Git répond « Your local changes to the following files would be
overwritten by merge », un fichier du programme a été modifié sur l'ordinateur : ne rien forcer, et signaler à Claude
le nom du fichier indiqué.

## Utilisation à chaque nouvelle période

1. Vider le dossier `entrees`, puis y déposer les **six exports** de la période :
   - `Visites_AAAAMMJJ-AAAAMMJJ.xlsx` (GPS)
   - `Visite_Evolucare_AAAAMMJJ-AAAAMMJJ.xlsx`
   - `ActesND_AAAAMMJJ-AAAAMMJJ.xlsx` (GPS)
   - `ActesND_Evolucare_AAAAMMJJ-AAAAMMJJ.xlsx`
   - `Hospi_AAAAMMJJ-AAAAMMJJ.xlsx` (GPS)
   - `Hospi_Evolucare_AAAAMMJJ-AAAAMMJJ.xlsx`
   - facultatif : `RDV_Horaire_….xlsx` (créneaux de rendez-vous des médecins : Date, TYPE, Médecin), pour la capacité horaire.
     Sans ce fichier, la dernière capacité horaire enregistrée dans le référentiel est réutilisée.
2. Double-cliquer sur **`LANCER_MONKOLE.bat`**.
3. Le classeur apparaît dans `sorties`, par exemple `Monkole_Activites_Capacites_01-21_Septembre_2026.xlsx`,
   avec un court résumé texte `..._resume.txt`.
4. En même temps, un second classeur est produit pour comparer les sites : `Monkole_CSMKL2_CHME_Activite_Charge_<période>.xlsx`.
   Les onglets sont organisés par type de tableau, pour que les colonnes aient la même largeur d'un site à l'autre :
   - **Charge individuelle** : colonnes Intervenant, Spécialité, Consultation, Avant 1 sem., Après 1 sem., Visites,
     Jours actifs, Moy / jour (classement sur la moyenne). À gauche CSMKL2 activité principale, puis urgences CHME ; à
     droite, côte à côte, CHME ambulatoire : spécialistes en cabinet, puis intervenants hors cabinet (kinésithérapie,
     soins, imagerie, pharmacie, médecine générale, UF non renseignée…) ;
   - **Lecture quotidienne** : CSMKL2, CHME ambulatoire (dernière colonne : cabinets occupés en même temps, sur 16) et
     urgences CHME (médecins de garde et médecins nommés), l'un sous l'autre, mêmes colonnes.
   - Infirmiers (nom terminé par INF) et spécialistes retenus : mêmes règles que le classeur principal (voir plus bas).

La période est lue dans le nom des fichiers (`20260901-20260921`). Les lignes hors période sont exclues
et signalées dans « Notez bien ».

## Ce que contient le classeur

Dashboard → toutes les feuilles CSMKL2 → toutes les feuilles CHME → analyses complémentaires → « Notez bien » (+ bases masquées).

| Feuille | Contenu |
|---|---|
| Dashboard | Tout sur un écran (zoom 78 %) : utilisation CSMKL2 et CHME, urgences, occupation des lits, actes ; tableau des consultations (capacité, cabinets comptés / physiques) ; courbes quotidiennes ; lecture **par semaine** ; lits par unité. Couleurs d'alerte. Chaque titre porte une explication au survol (petit triangle rouge) ; lexique complet dans « Notez bien » |
| CSMKL2 | Synthèse, lecture quotidienne, **charge individuelle avec la moyenne de visites par jour actif** (classement de la plus haute à la plus basse) |
| CHME | Occupation sur les lits réels (GPS + Evolucare), occupation par unité, cabinets de spécialistes, ambulatoire, urgences, spécialités |
| … médecins | Médecins en lignes, jours du mois en colonnes (dimanches en violet), 4 lignes par médecin |
| … jours | Date → Jour → Médecin, filtre sur la date pour voir qui a consulté un jour donné |
| … actes | Spécialité → sous-spécialité → acte (groupes « + »), GPS sur Date_V, Evolucare sur DATEHEURE |
| Capacité horaire | CHME ambulatoire : capacité de chaque médecin (créneaux de rendez-vous par jour, durée d'une consultation, plage horaire), comparée au repère de 24 ; par spécialité et par médecin, remplissage des créneaux et **présence moyenne par jour** (première visite → fin de la dernière consultation) |
| Plannings | Moyennes par jour de la semaine (visites, cabinets, médecins programmés), visites par heure d'enregistrement, **spécialistes présents et cabinets occupés en même temps par jour de la semaine**, écart aux 16 cabinets (base des rotations de salles) |
| Séjours | Par unité : entrées, sorties, durée moyenne de séjour (GPS ; Evolucare sur sorties réelles), séjours sans sortie dont ceux entrés depuis plus de 7 jours |
| Rotation des lits | Par unité : entrées, sorties définitives et prévues (Evolucare, 4 jours), patients hospitalisés, journées (nuits), **rotation** (sorties par lit), intervalle de rotation, **lits repris le même jour** ; par jour ; liste des séjours avec **numéro de dossier**, dates, statut de sortie, dossier qui a repris le lit / dont il a pris le lit |
| Prises en charge | Visites par organisme (MONKOLE AMO, privé, conventions…) et détail des libellés PEC |
| Origine patients | Dossiers par commune de Kinshasa (adresse des exports) |
| Qualité saisie | Par utilisateur : visites sans médecin, sans UF, sans motif, sans date de naissance, sans sexe (pour cibler la formation) |
| Historique | Une ligne par période traitée sur l'ordinateur (valeurs par jour) et évolution par rapport à la période précédente |
| Notez bien | Règles, contrôles quantitatifs (écarts attendus : 0), sources, rapprochements de noms, lexique des termes du Dashboard |

Règles conservées : repère de 24 visites par médecin en cabinet et par jour (cabinet compté à partir de 2 visites),
visites isolées comptées, suivi hospitalier séparé, activités secondaires CSMKL2 = **MAISON ROSE**, dossiers sans date
d'entrée comptés sans durée inventée, produits Evolucare séparés des actes.

Règles fixées avec le directeur des opérations (septembre 2026) :

- **Moyenne / jour actif** = visites du médecin / ses jours actifs (CSMKL2, charge individuelle), sans comparaison au repère ;
- **Lits occupés** : patients présents au **recensement de minuit** (heure modifiable dans le référentiel) : chaque
  jour donne un nombre entier de lits ; la moyenne du mois est affichée arrondie à l'unité.
  Les exports ne donnent pas le numéro du lit : un lit est « repris le même jour » quand, dans la même unité, une entrée
  suit une sortie le même jour ;
- **Lits** : 104 lits réels au CHME — chirurgie 13, gynéco-obstétrique 27, médecine interne 15, néonatologie 12, pédiatrie 13,
  urgences 5, soins intensifs pédiatriques 12, réanimation 7 — d'où un taux d'occupation par unité (les lits paramétrés dans
  GPS et Evolucare comprennent des lits fictifs et ne sont pas utilisés). Les journées GPS
  et Evolucare sont additionnées : un patient n'est suivi que dans un des deux logiciels (migration en cours). Les dates de
  sortie Evolucare : le logiciel propose une sortie à 4 jours dès l'admission et les services n'utilisent pas la fonction
  de sortie ; une sortie à exactement 4 jours est une **sortie prévue** (elle termine le séjour et libère le lit, mais
  n'entre pas dans la durée moyenne de séjour), les autres dates (plus courtes ou plus longues) sont des **sorties
  définitives** (durée modifiable dans le référentiel). Les séjours entrés avant le début de la période n'ont pas de date d'entrée dans les
  exports : les premiers jours sont sous-estimés, le chiffre du **dernier jour** est le plus représentatif ;
- **Cabinets physiques** : 6 à CSMKL2, 16 de spécialistes au CHME. N'ouvrent ni cabinet ni capacité de spécialiste
  (leurs visites restent comptées) : nutrition, kinésithérapie, soins infirmiers, laboratoire, imagerie, pharmacie,
  documents médicaux, médecine générale / famille (médecins de CSMKL2 passés au CHME), UF non renseignée (liste
  modifiable). Un cabinet peut accueillir deux spécialistes qui se succèdent : les **cabinets occupés** d'un jour sont le
  nombre maximal de spécialistes présents **en même temps**, comparé aux 16 cabinets ;
- **Plage de présence (CHME ambulatoire)** : un médecin est considéré présent de sa première à sa dernière visite
  enregistrée du jour, plus une consultation (durée de ses rendez-vous, sinon médiane de sa spécialité, sinon 20 min).
  Quand son nom n'apparaît plus, il a fini ou a été remplacé : sa capacité du jour est limitée aux créneaux de cette plage,
  sans descendre sous le nombre de patients vus. L'utilisation CHME ambulatoire ne compte que les visites des cabinets
  comptés (sans les visites hors cabinet, sans médecin ou isolées) ;
- **Urgences CHME** : le nom du médecin manque souvent dans Evolucare ; la capacité est donc celle de la **permanence** :
  médecins de garde × 24 visites, chaque jour de la période (1 médecin de garde par défaut, modifiable dans le référentiel ;
  0 = ancien calcul sur les médecins nommés). Toutes les visites des urgences comptent dans l'utilisation (sauf
  infirmiers « INF ») ; la lecture quotidienne affiche les médecins de garde et le nombre de **médecins nommés** par jour ;
- **Couleurs d'alerte** : orange sous 50 %, vert de 50 à 85 %, rouge à partir de 85 % ; rouge aussi quand les cabinets
  comptés un jour dépassent les cabinets physiques ;
- **Infirmiers d'Evolucare** (nom terminé par **INF**) : ils ne consultent pas. Leurs visites restent dans les volumes,
  mais sans cabinet, sans capacité, hors utilisation et hors listes de charge individuelle (paramètre du référentiel,
  1 = oui, 0 = non) ;
- **Spécialistes en cabinet** : intervenants comptés comme spécialistes en cabinet même si leur spécialité est hors
  cabinet (ex. **MWAMOLANDA**, nutrition) — feuille « Spécialistes en cabinet » du référentiel ;
- **Mise en forme** : dans tous les classeurs (activités et capacités, CSMKL2 et CHME, diagnostics), les noms de
  colonnes et les valeurs chiffrées sont centrés ; les libellés (noms, jours, spécialités) restent à gauche ;
- **Capacité horaire (CHME ambulatoire)** : le repère de 24 visites est une estimation théorique. Quand le fichier des
  rendez-vous est fourni, la capacité d'un médecin devient son nombre de créneaux par jour (médiane) ; un médecin sans
  rendez-vous connu reçoit la médiane de sa spécialité, à défaut 24. CSMKL2 (surtout sans rendez-vous) et les urgences
  gardent le repère de 24. Un médecin peut recevoir plus (patients sans rendez-vous) ou moins (absences) que ses créneaux.

## Adapter les règles sans toucher au code : `Referentiel_Monkole.xlsx`

Créé au premier lancement à côté du programme. On peut y modifier :

- **Paramètres** : 24 visites par jour, seuil de 2 visites, 6 cabinets CSMKL2, 16 cabinets CHME, seuils d'alerte (50 % et 85 %),
  capacité horaire des rendez-vous (1 = oui, 0 = repère de 24), durée d'une consultation sans rendez-vous connu (20 min),
  capacité limitée à la plage de présence (1 = oui, 0 = non), infirmiers « INF » non consultants (1 = oui, 0 = non), médecins de garde aux urgences (1) ;
- **Capacité horaire** : créneaux par jour de chaque médecin, remplis automatiquement à partir du fichier des rendez-vous ;
- **Lits CHME** : lits réels par unité (leur total, 104, est la capacité du CHME) ;
- **Hors cabinets CHME** : spécialités qui n'occupent pas un des cabinets de spécialistes (visites conservées, sans cabinet ni capacité) ;
- **Spécialistes en cabinet** : noms (ou partie du nom) comptés en cabinet malgré une spécialité hors cabinet (MWAMOLANDA) ;
- **MAISON ROSE** : UF rattachées ;
- **UF visites** : UF → spécialité (à compléter quand « Notez bien » signale une UF nouvelle) ;
- **Catégories Evo** et **Produits Evo** : harmonisation des actes Evolucare ;
- **Alias médecins** : rapprochements de noms confirmés (ex. `KALENDA FARID` → `KALENDA NUMBI FARID`).

Si un nouveau libellé apparaît dans les exports, le programme ne devine rien : il le garde tel quel et le liste
dans « Notez bien », rubrique *À valider*.

Un référentiel d'une version précédente est complété automatiquement au lancement (valeurs déjà saisies conservées).

## Vérification faite sur la période du 1er au 15 septembre 2026

À partir des six exports du 01-15/09, le classeur de la première version a été comparé cellule par cellule à la version
retenue : médecins et jours CSMKL2 et toutes les lignes d'actes sont **identiques** (Dashboard, CSMKL2 et CHME ont depuis
été remaniés à la demande du directeur des opérations). Différences voulues et limitées :

- le titre « MS » est retiré de tous les noms (la version retenue le gardait pour 3 intervenants seulement) ;
- l'ordre de deux actes **à égalité** de volume suit l'ordre alphabétique (il était arbitraire dans la version retenue) ;
- un acte Evolucare sans libellé est affiché « (acte sans libellé) » au lieu d'une case vide ;
- les chiffres sont enregistrés comme valeurs (lisibles aussi sur téléphone) ; les contrôles de cohérence sont
  dans « Notez bien ».

## Partie 2 — Diagnostics et composition des familles

`LANCER_DIAGNOSTICS.bat` reproduit le classeur **« Diagnostics et composition des familles »** de la version retenue
(`Monkole_Diagnostics_Composition_Familles_01-15_Septembre_2026`) : Dashboard sur un écran (disque des 16 familles,
12 diagnostics les plus fréquents, tranches d'âge et sexe, sources ; explication de chaque terme au survol ; lexique
complet dans « Notez bien »), Composition des familles (chaque famille à 100 %,
global et par site), **Âge et sexe** (dossiers et diagnostics par tranche d'âge et par sexe, trois diagnostics les plus
fréquents par tranche, familles par âge, dix premiers diagnostics chez les femmes et chez les hommes), **Évolution hebdo**
(surveillance du paludisme, du syndrome paludo-grippal, de la grippe et de la typhoïde avec leurs hypothèses seules ; 15
diagnostics les plus fréquents et familles, semaine par semaine), **Par spécialité** (diagnostics par UF), CSMKL2,
CSMKL2 diagnostics, CHME, CHME diagnostics, Dictionnaire, **Historique** (une ligne par période traitée), Notez bien.

Tranches d'âge : moins d'un an, 1-4, 5-14, 15-24, 25-49, 50-64, 65 ans et plus (âge au premier jour du dossier dans la
période, calculé avec la date de naissance de l'export).

Règles conservées : un diagnostic compte une fois par dossier et logiciel sur la période ; les hypothèses seules
restent à part ; récurrent = au moins deux dossiers ; pas de patients uniques entre logiciels ; lignes sans diagnostic
exploitable, sigles à clarifier et textes GPS de 50 caractères signalés.

### Le dictionnaire : `Dictionnaire_Diagnostics.xlsx`

Il contient les 1 557 formulations de la version retenue et les 1 170 formulations nouvelles du 01 au 28 septembre 2026
(2 727 au total, 437 diagnostics regroupés), déjà classées (texte d'origine → diagnostic regroupé →
famille, avec le statut : sans marqueur de doute, hypothèse, contexte, à clarifier…).

- **Feuille Formulations** : une ligne par formulation et par diagnostic regroupé (une phrase composite occupe
  plusieurs lignes avec le même ID). La colonne *Versions exactes* contient les textes d'origine.
- **Feuille Groupes** : code, libellé, famille et nature de chaque diagnostic regroupé.

### Nouvelles formulations (à chaque nouvelle période)

Les médecins écrivent librement : chaque période apporte des textes jamais vus. Le programme :

1. reconnaît les textes connus, y compris avec d'autres majuscules, accents ou espaces ;
2. **classe automatiquement** un texte nouveau seulement s'il se décompose entièrement en morceaux déjà connus
   (ex. « HTA / DT2 ») — ces lignes sont comptées et signalées « à valider » ;
3. met **à classer** tous les autres : ils restent hors du disque (famille « À clarifier ») et sont listés dans la feuille
   *À classer* et dans `sorties/Diagnostics_a_classer_<période>.xlsx`, avec une **suggestion pré-remplie** quand une
   expression connue est retrouvée dans le texte (suggestion non comptée tant qu'elle n'est pas validée).

Pour les intégrer : ouvrir `Diagnostics_a_classer_…xlsx`, vérifier / compléter *Code groupe* et *Statut*, copier les
lignes à la fin de la feuille *Formulations* du dictionnaire, enregistrer, relancer `LANCER_DIAGNOSTICS.bat`.
Aide possible de Claude gratuit : `PROMPT_CLAUDE_DIAGNOSTICS.md` (on n'y colle que des textes de diagnostic, sans
numéro de dossier).

Test réalisé : en retirant du dictionnaire les 118 formulations ajoutées par Astra le 15/09, le programme en classe 4
automatiquement (toutes exactes), en met 113 à classer (43 avec suggestion, 57 codes suggérés dont 3 erronés) ; une fois
les lignes complétées et copiées, il retrouve exactement les 2 440 diagnostics, 334 différents et 443 hypothèses seules.

### Vérification sur la période du 1er au 15 septembre 2026

Comparaison cellule par cellule avec la version retenue : Composition familles, CSMKL2 diagnostics, CHME diagnostics,
Dictionnaire et Groupes globaux **identiques** ; les chiffres du Dashboard, de CSMKL2 et de CHME sont les mêmes (leur
présentation a été resserrée sur un écran à la demande du directeur des opérations). « Notez bien » garde la même structure, mais les textes propres à la mise à jour
d'Astra (comparaison avec l'export 01-14) sont remplacés par les indicateurs de la période (formulations nouvelles, à classer…).
Le disque n'a plus de légende : les couleurs des familles figurent dans le tableau placé à côté.

## Partie 3 — Hospitalisés Evolucare : diagnostics à remplir

Les exports Evolucare ne contiennent pas le diagnostic d'hospitalisation. `LANCER_HOSPI_DIAG.bat` prépare, à partir de
`Visite_Evolucare_…` et `Hospi_Evolucare_…`, le fichier `sorties/Hospitalises_Evolucare_Diag_AAAAMMJJ-AAAAMMJJ.xlsx` :
une ligne par séjour, à compléter dans la colonne **Diag** (fond jaune) en regardant l'application de l'hôpital.

| Colonne | D'où vient la valeur |
|---|---|
| Date d'entrée | `Date_Entree` du fichier Hospi_Evolucare |
| Date Sortie | sortie réelle : dernier jour où le patient figure dans l'extraction de 8 h ; vide = encore hospitalisé à la dernière extraction. La `Date_Sortie` d'Evolucare n'est reprise que si le fichier n'a pas les colonnes d'extraction |
| Patient | `Nom_patient` (Hospi, sinon visites) |
| Date de Naissance | `DOB` des visites Evolucare du même `Num_Dossier` |
| Sexe | `Sexe` des visites Evolucare du même `Num_Dossier` |
| Société | `PEC` (Hospi, sinon visites) |
| UF | `UF` des visites Evolucare du même `Num_Dossier` datées pendant le séjour (la plus fréquente ; à défaut, celle de ses autres visites) |
| Diag | à remplir à la main |
| Site | `Etablissement` des visites du même `Num_Dossier`, s'il est unique (CSMKL2 ou CHME) |
| Num_Dossier | ajouté en dernière colonne, pour retrouver le patient dans l'application et reprendre la saisie |

Les cases à fond orange sont absentes des exports (patient sans visite Evolucare dans le fichier des visites, ou vu sur
les deux sites) : les compléter si besoin. La feuille « Notez bien » donne les règles et les chiffres de la période.

**La saisie n'est pas perdue en relançant** : les cases Diag, Site, Date de Naissance, Sexe et UF déjà remplies dans
les fichiers `Hospitalises_Evolucare_Diag_…` du dossier `sorties` sont reprises pour le même séjour (même `Num_Dossier`,
même date d'entrée), y compris d'une période à l'autre ; si deux fichiers diffèrent, celui enregistré le plus récemment
l'emporte. Continuer la saisie dans le fichier le plus récent, garder les anciens fichiers dans `sorties`, fermer le
fichier dans Excel avant de relancer et ne pas modifier les colonnes `Num_Dossier` et Date d'entrée. Si un séjour déjà
diagnostiqué n'est plus dans les exports (date d'entrée corrigée dans Evolucare, par exemple), l'ancien fichier est
d'abord conservé sous le nom `…_sauvegarde_<date>.xlsx`.

## Avec Claude gratuit (facultatif)

Les exports n'ont pas besoin d'être envoyés à Claude. Pour faire rédiger un commentaire pour le directeur,
ouvrir le fichier `..._resume.txt` produit dans `sorties`, puis copier le contenu de `PROMPT_CLAUDE.md` suivi du résumé
dans une conversation Claude.

## Confidentialité

Les exports et les classeurs produits contiennent des numéros de dossiers (et, pour `Hospitalises_Evolucare_Diag_…`,
les noms des patients) : ils restent dans `entrees` et `sorties`, qui ne sont pas versionnés (`.gitignore`). Seuls le programme, le référentiel et le dictionnaire des
formulations (textes de diagnostics sans numéro de dossier ni identité) sont conservés dans le dépôt.
