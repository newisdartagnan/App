# MediHome — La médecine vient à vous

Plateforme où le patient demande une consultation, réserve un créneau, paie
d'avance par Mobile Money, est consulté en vidéo par un médecin, puis reçoit
son ordonnance et ses résultats validés par ce médecin. Le cahier des charges
complet est dans le document « Cahier des charges — Plateforme de
téléconsultation SIH (Kinshasa) ».

L'application s'appelle **MediHome** (logo et devise « La médecine vient à
vous. » dans `public/images`). Le dossier, le projet Docker et le dépôt gardent
le nom technique `doc-and-i`.

## Ce qui fonctionne aujourd'hui

| Exigence | Contenu | État |
| --- | --- | --- |
| CPT-01 | Inscription et connexion par numéro de téléphone et code SMS à usage unique | Fait |
| CPT-02 | Profil du patient (nom, sexe, date de naissance, commune, langue, contact d'urgence) | Fait |
| CPT-04 | Consentement à la téléconsultation et au traitement des données, horodaté et révocable | Fait |
| CPT-05 | Compte médecin créé par un administrateur (commande), lien d'activation, vérification à l'Ordre | Fait |
| CPT-06 | Connexion du personnel : courriel, mot de passe et code TOTP (ou code de récupération) | Fait |
| RDV-04 | Côté médecin : plages hebdomadaires, absences, agenda en lecture | Fait |
| — | Rôles du cahier des charges (patient, médecin, laboratoire, caisse…) | Fait |
| — | En-têtes de sécurité, identifiants UUID, interface installable (PWA, manifeste) | Fait |
| RDV-01, RDV-02 | Demande de consultation (motif, symptômes, pièces jointes) et tri des urgences, chaque question à répondre explicitement | Fait |
| RDV-03 à RDV-05 | Choix par spécialité, médecin ou premier disponible ; créneaux libres ; réservation bloquée 15 min en attente de paiement | Fait |
| RDV-06, RDV-07 | Rappels SMS 24 h et 1 h avant ; annulation et report selon RG-04/05/06 ; annulation par le médecin depuis son agenda | Fait |
| PAY-01 | Tarif en USD ou en CDF au taux du jour, saisi par la caisse (bornes, second agent au-delà de 10 % d'écart) | Fait |
| PAY-02 à PAY-04 | Paiement Mobile Money et carte par l'agrégateur ; rendez-vous confirmé seulement par le rappel signé de l'opérateur, une seule fois | Fait (pilote « simulation » ; agrégateur réel à choisir) |
| PAY-05, PAY-08 | Factures et avoirs numérotés, non modifiables, reçu par SMS et en PDF | Fait |
| PAY-06 | Rapprochement quotidien avec le relevé de l'agrégateur, écarts à traiter | Fait |
| PAY-07 | Remboursement validé par un second agent de caisse, rendu sur le même moyen | Fait |
| PAY-09 | Journal de caisse ; reversement des honoraires préparé et payé par deux agents | Fait |
| RG-01 à RG-05 | Paiement d'avance, idempotence, paiement tardif (créneau repris ou remboursé), remboursement à l'annulation | Fait |
| — | Consultation du jour, sans rendez-vous (voyage, visa) : demande aux médecins de garde, le premier qui accepte fixe l'heure, paiement ordinaire | Fait |

## Lancer l'application (Docker, rien à installer d'autre)

Dans PowerShell ou Git Bash, depuis `Hospistal\doc-and-i` :

```bash
docker compose up -d --build
```

Puis ouvrir <http://localhost:8097>. Au premier démarrage, le conteneur
installe les dépendances, crée le `.env`, génère la clé, crée les tables et les
rôles (quelques minutes la première fois).

**Le code SMS en développement** : aucun SMS n'est envoyé (`SMS_DRIVER=log`).
Le code s'écrit dans le journal :

```bash
docker compose exec app tail -n 5 storage/logs/laravel.log
```

| Service | Adresse sur le poste |
| --- | --- |
| Application | <http://localhost:8097> |
| PostgreSQL (pgAdmin, DBeaver) | `localhost:5437`, base `doc_and_i`, utilisateur `doc_and_i`, mot de passe `changeme` |

Les ports diffèrent de ceux de dpi-rdc (8080, 5433) : les deux projets
tournent en même temps.

**Données de démonstration** (en local seulement) : deux médecins fictifs
(médecine générale, pédiatrie) avec des plages du lundi au vendredi et un prix
indicatif de 10 USD, pour tester la réservation. Les vrais prix sont à fixer
par le client. Une réservation reste « en attente de paiement » 15 minutes,
puis le créneau est libéré.

**Le paiement en développement** : aucun argent ne circule
(`PAIEMENT_FOURNISSEUR=simulation`, interdit hors local et tests). Après
« Payer », la page d'attente propose « Simuler : paiement réussi / échoué » :
le rappel signé qu'enverrait l'opérateur suit le même chemin qu'un vrai. Le
paiement en CDF demande d'abord un taux du jour saisi par la caisse.

Arrêter : `docker compose down`. Tout effacer, base comprise :
`docker compose down -v`.

**HTTPS ou localhost obligatoire** : l'historique du navigateur est chiffré
(un « Retour » après déconnexion ne réaffiche ni dossier ni clé de double
authentification). Ce chiffrement n'existe que sur une page sécurisée :
`http://localhost:8097` fonctionne, une adresse IP du réseau local en HTTP non.

## Comptes du personnel (médecins)

En attendant l'écran d'administration, un administrateur crée le compte d'un
médecin en ligne de commande. Aucun mot de passe n'est créé ni affiché : la
commande affiche un lien d'activation à usage unique, valable 72 heures, à
transmettre au médecin seul.

```bash
docker compose exec app php artisan personnel:creer-medecin \
  --email=dr.exemple@doc-and-i.local --telephone=0810000003 \
  --nom=Exemple --prenom=Marie --specialite=pediatrie --ordre=CNOM-0003
docker compose exec app php artisan personnel:verifier-ordre dr.exemple@doc-and-i.local
docker compose exec app php artisan personnel:lien-activation dr.exemple@doc-and-i.local
```

Par le lien, le médecin choisit son mot de passe (12 caractères au moins),
relie une application d'authentification (QR code ou clé), puis note ses
8 codes de récupération. Il se connecte ensuite sur
<http://localhost:8097/personnel/connexion>. Tant que l'Ordre n'est pas vérifié,
il n'est pas proposé aux patients.

Les médecins de démonstration (`medecin.demo@doc-and-i.local`,
`pediatre.demo@doc-and-i.local`) doivent eux aussi être activés :
`php artisan personnel:lien-activation medecin.demo@doc-and-i.local`.

### Caisse

Un agent de caisse se crée de la même façon, avec son rôle :

```bash
docker compose exec app php artisan personnel:creer-compte --role=caisse \
  --email=caisse@doc-and-i.local --telephone=0810000013 --nom=Exemple --prenom=Rose
```

La démonstration locale crée deux agents (`caisse1.demo@doc-and-i.local`,
`caisse2.demo@doc-and-i.local`), à activer par `personnel:lien-activation` :
deux personnes sont nécessaires, un remboursement n'étant jamais validé par
celui qui l'a demandé, ni un reversement payé par celui qui l'a préparé.
L'espace caisse est sur <http://localhost:8097/personnel/caisse>.

Tâches planifiées (service `scheduler`) : `paiement:executer-remboursements`
chaque minute, `paiement:rapprocher` chaque nuit pour la veille (relançable
pour un jour : `php artisan paiement:rapprocher 2026-12-07`). Les reversements
exigent `DOC_AND_I_COMMISSION_POURCENT` (décision du client, pas de défaut).

Garde-fous réglables dans `config/caisse.php` : bornes du taux du jour (500 à
10 000 CDF pour un dollar), écart au-delà duquel un second agent confirme le
taux (10 %), relances d'un remboursement resté sans réponse de l'opérateur
(12 essais, toutes les 5 minutes, puis « À suivre » pour la caisse).

## Administration

L'espace administrateur (<http://localhost:8097/personnel/admin>) est réservé
au rôle `admin_fonctionnel`. Un compte administrateur ne se crée JAMAIS depuis
l'écran : seulement par la commande, sur le serveur, pour qu'un administrateur
ne puisse pas fabriquer d'autres administrateurs. Par exemple, pour le compte
réel de l'administrateur désigné par le client :

```bash
docker compose exec app php artisan personnel:creer-compte --role=admin_fonctionnel \
  --email=<courriel professionnel> --telephone=<mobile RDC> --nom=Ikula --prenom=Boris
```

La commande affiche un lien d'activation à usage unique (72 heures), à lui
transmettre en main propre ; s'il se perd : `php artisan personnel:lien-activation <courriel>`.
Une fois connecté, l'administrateur gère dans « Personnel » :

- la création des comptes médecin (spécialité, numéro d'Ordre), caisse,
  laboratoire (rattaché à un laboratoire partenaire actif), coordination et
  support ; le lien d'activation s'affiche une seule fois, à transmettre à la
  personne seule, et un nouveau lien invalide l'ancien ;
- la vérification à l'Ordre des médecins (sans elle, pas proposés aux
  patients), leur spécialité et leur présentation, leur planning ;
- la désactivation (motif obligatoire, session coupée, rien n'est supprimé) et
  la réactivation. Un médecin qui a des rendez-vous confirmés à venir n'est
  désactivé qu'après leur annulation, depuis son espace, ou depuis la fiche
  avec remboursement intégral des patients (RG-05).

Règles de sécurité de l'espace :

- **Quatre yeux sur l'Ordre** : l'administrateur qui a créé ou réactivé un
  compte médecin ne vérifie pas lui-même son inscription à l'Ordre ; il faut
  un second administrateur. Prévoir donc deux administrateurs.
- Un médecin réactivé doit être vérifié de nouveau à l'Ordre.
- Les comptes administrateurs et d'audit ne se créent, ne s'activent, ne se
  désactivent et ne se réactivent que par commande, sur le serveur :

  ```bash
  docker compose exec app php artisan personnel:desactiver <courriel> --motif="Départ"
  docker compose exec app php artisan personnel:reactiver <courriel>
  ```
- Une désactivation ferme aussi les sessions déjà ouvertes, même si le compte
  est réactivé ensuite.

Chaque action est inscrite au « Journal », en lecture seule. Les actions faites
par commande (création d'un administrateur) n'y figurent pas : elles n'ont
pas d'auteur connecté.

Démonstration locale : un administrateur fictif, `admin.demo@doc-and-i.local`,
à activer par `php artisan personnel:lien-activation admin.demo@doc-and-i.local`.

## Note de consultation et ordonnance (DOS-02, PRE-01 à PRE-03)

- **Note** : rédigée par le médecin du rendez-vous dans la salle (enregistrée
  automatiquement) ou après, depuis l'agenda (« Consultations terminées »,
  bouton « Note »). Signée, elle ne change plus ; on la complète par un
  avenant daté et signé.
- **Diagnostic CIM-11** : le référentiel est **à fournir par le client**. En
  attendant, le code et le libellé sont saisis librement ; seule la forme du
  code est contrôlée (ex. `BA00`, `1A00.0`, `CA40.Z`).
- **Ordonnance** : « Signer et émettre » lui donne un numéro `OR-AAAA-NNNNNN`
  sans trou, une empreinte et un code de vérification ; elle ne se modifie
  plus (une erreur se corrige par une nouvelle). Le patient reçoit un SMS
  sans contenu médical et la retrouve dans « Mes ordonnances » (PDF avec QR
  code). Le pharmacien scanne le QR code : la page publique
  `/verification-ordonnance/{code}` dit si l'ordonnance est authentique ou
  altérée, et ne montre le patient que par ses initiales.
- **Alertes à la prescription (PRE-02)** : une allergie active déclarée au
  dossier du patient, retrouvée dans le nom du médicament (sans accents ni
  casse), bloque l'émission tant que le médecin ne coche pas « je maintiens
  cette prescription » ; ce maintien est tracé (table `alertes_prescription`).
  Les interactions majeures suivent le même mécanisme, à partir de la table
  `interactions_medicamenteuses` (DCI A, DCI B, message), **livrée vide** :
  son contenu est médical et doit être fourni et validé par le pharmacien du
  client. L'application n'invente aucune donnée médicale (ni familles
  d'allergènes, ni correspondance entre nom commercial et DCI).
  La comparaison se fait par mots (« Allergie à la pénicilline »,
  « pénicillines » alertent face à « Pénicilline V ») : un faux positif, que
  le médecin maintient, vaut mieux qu'une allergie ignorée.
- **Identités figées** : le nom et la date de naissance du patient, le nom et
  le numéro d'Ordre du médecin sont recopiés dans l'ordonnance à la signature
  et couverts par le sceau ; le PDF et la vérification les lisent là.

**Question ouverte (décision du client)** : une ordonnance émise ne peut
aujourd'hui ni être révoquée, ni être marquée « délivrée » par le pharmacien.
La même ordonnance peut donc être présentée dans plusieurs pharmacies, et une
ordonnance émise par erreur reste « authentique » à la vérification (seule une
nouvelle ordonnance la corrige). Faut-il une révocation par le médecin
(motif, date) et une marque de délivrance (par qui, quand), visibles sur la
page de vérification ?

## Certificats médicaux et résumé de consultation

- **Certificats** : le médecin du rendez-vous, pendant la consultation ou
  après (consultation terminée), émet une attestation de consultation, un
  certificat de repos ou un certificat d'aptitude (apte, apte avec
  restrictions, inapte). « Signer et émettre » lui donne un numéro
  `CM-AAAA-NNNNNN` sans trou, un sceau et un code de vérification ; il ne se
  modifie plus (une erreur se corrige par un nouveau). Le patient reçoit un
  SMS sans contenu médical et le retrouve dans « Mes certificats » (PDF avec
  QR code). L'employeur ou l'école scanne le QR code : la page publique
  `/verification-certificat/{code}` dit s'il est authentique ou altéré, et ne
  montre le patient que par ses initiales.
- **Repos** : jamais antidaté (au plus tôt le jour de la consultation),
  début au plus 7 jours après, **15 jours au plus** (`CERTIFICAT_REPOS_JOURS_MAX`) :
  au-delà, le patient doit être revu. **Durée à confirmer par le client.**
- Le certificat ne porte aucun diagnostic (secret médical) ; l'écran le
  rappelle au médecin pour les mentions libres.
- **Résumé pour le patient** : en fin de consultation, le médecin envoie en
  mots simples ce que le patient doit retenir (ce qui a été vu, quoi faire,
  quand reconsulter ou aller aux urgences, prochain contrôle). Signé, non
  modifiable : une correction est un nouveau résumé. Le patient le lit sur la
  page de son rendez-vous, avec les liens vers ses ordonnances et
  certificats de ce rendez-vous. La note de consultation (DOS-02) reste le
  document médical.
- Chaque lecture des certificats et résumés par le médecin est notée au
  journal des accès du patient.

## Consultation par téléphone

À la réservation, le patient choisit **en vidéo** (par défaut) ou **par
téléphone** : le médecin l'appelle alors sur le numéro de son compte (vérifié
par SMS), utile quand internet est faible. Même prix qu'en vidéo (à revoir si
le client fixe un tarif propre).

- Le patient n'ouvre rien : la page de son rendez-vous dit « le médecin va
  vous appeler au … » ; le rappel SMS d'une heure aussi.
- Le médecin ouvre la consultation depuis son agenda (dossier, note,
  ordonnance, certificats, résumé), voit le numéro du patient, l'appelle,
  puis touche **« Le patient a répondu »** : la consultation commence. Il la
  termine après 2 minutes au moins, ou la déclare interrompue (patient
  remboursé, RG-07). Le numéro n'est montré qu'au médecin de ce rendez-vous,
  pendant l'ouverture de la consultation.
- **Patient injoignable** : 10 minutes après l'heure, le médecin venu à
  l'heure le constate s'il n'a pas noté d'appel (pas de remboursement).
- **Médecin qui n'appelle pas** : 10 minutes après l'heure, le patient le
  signale depuis la page de son rendez-vous (remboursement intégral).
- À la fermeture de la salle, un appel jamais noté vaut absence du médecin
  (le patient est remboursé) : c'est au médecin de noter l'appel.
- **« J'ai bien été appelé »** : aucune machine ne prouve l'appel, le médecin
  le déclare. À la fin, le patient reçoit un SMS et répond sur la page de son
  rendez-vous : « Oui, j'ai bien été appelé » ou « Non, je n'ai pas été
  appelé », une seule fois, dans les **72 heures** (`TLC_CONFIRMATION_APPEL_HEURES`).
  Les honoraires du médecin (reversement) attendent : appel confirmé, ou
  délai passé sans réponse (le silence vaut accord). Un appel **contesté**
  bloque les honoraires jusqu'à la décision de la caisse (« Appels
  contestés ») : maintenir les honoraires, ou demander le remboursement du
  patient (validé par un second agent). Décision et motif sont tracés.
  Le patient est prévenu de la décision par SMS ; le médecin voit l'état de
  la confirmation dans son agenda (« Consultations terminées »).
- **Patient injoignable, constaté par le médecin** : le patient est prévenu
  par SMS et la même question lui est posée (« Le médecin a noté que vous
  n'avez pas répondu à son appel. Est-ce exact ? ») ; les honoraires
  attendent sa réponse ou les 72 heures, comme pour un appel.

## Visite à domicile

Troisième mode, après la vidéo et le téléphone : **le médecin vient chez le
patient**. Rien n'est ouvert au départ : l'administrateur décide où et avec
quels médecins.

Mise en place, dans l'espace administrateur :

- **« Visites à domicile »** : les 24 communes de Kinshasa, toutes fermées et
  sans frais au départ. Pour chacune : frais de déplacement (0 = offert),
  devise (USD ou CDF), ouverture. Une commune ne s'ouvre qu'avec des frais
  fixés. Chaque changement est noté au journal et vaut pour les réservations
  suivantes : une visite déjà réservée garde ses frais.
- **Fiche du médecin** : case « Fait des visites à domicile », décochée par
  défaut. La décocher n'annule pas les visites déjà réservées (elles ne
  peuvent plus être déplacées, seulement annulées).

Réservation :

- Le choix « À domicile » n'apparaît que si un médecin de la spécialité se
  déplace et qu'au moins une commune est ouverte dans la devise du tarif.
- Le patient choisit sa commune, donne son adresse et, s'il veut, un repère.
  Il paie d'avance la consultation et les frais de sa commune ensemble ; la
  facture détaille la part du déplacement.
- **Temps de trajet** : le médecin garde 30 minutes libres avant et après
  chaque visite (`DOMICILE_TRAJET_MINUTES`). Les heures proposées en tiennent
  compte, au report aussi.
- L'adresse et le repère sont chiffrés en base. Ils ne sont montrés qu'au
  patient et au médecin de ce rendez-vous une fois confirmé (agenda,
  consultation), jamais dans un SMS ni dans la liste « Mes rendez-vous ». Le
  rappel SMS dit seulement « le médecin viendra chez vous ».

Le jour de la visite :

- Le médecin ouvre la visite depuis son agenda : adresse, numéro du patient
  (s'il ne trouve pas la maison), dossier, note, ordonnance, certificats. Pas
  de vidéo ni de messagerie. Arrivé, il touche **« Je suis chez le patient »** :
  la consultation commence ; il la termine après 2 minutes au moins.
- **Patient absent** : 30 minutes après l'heure (`DOMICILE_RETARD_ABSENCE_MINUTES`,
  jamais moins que les 10 minutes de la vidéo), le médecin constate l'absence
  (pas de remboursement). Le patient est prévenu par SMS et peut répondre
  « Non, j'étais là ».
- **Médecin qui ne vient pas** : 30 minutes après l'heure, le patient le
  signale depuis la page de son rendez-vous (remboursement intégral,
  déplacement compris). Une arrivée jamais notée vaut absence du médecin à la
  fermeture de la salle.
- **Visite interrompue** : remboursement intégral, déplacement compris.
- **« Le médecin est-il bien venu chez vous ? »** : comme au téléphone, le
  patient confirme ou conteste dans les 72 heures ; une contestation bloque
  les honoraires jusqu'à la décision de la caisse (« Appels contestés »).

À confirmer par le client (réglages de démonstration) : les 30 minutes de
trajet et de retard toléré ; des frais par commune, les mêmes pour tous les
médecins ; la commission de la plateforme prise aussi sur les frais de
déplacement ; le remboursement intégral, déplacement compris, d'une visite
interrompue ; l'autorisation des médecins par l'administrateur seul.

## Consultation du jour (sans rendez-vous)

Pour le patient qui doit consulter **aujourd'hui** (certificat pour un
voyage, un visa…) et ne peut pas attendre un créneau du lendemain.

Côté patient :

- Après sa demande, sur l'écran de choix : **« Aujourd'hui, au plus vite »**,
  avec le nombre de médecins de garde. Il choisit la vidéo ou le téléphone,
  et l'heure limite : dans l'heure, dans les 2 heures ou dans les 4 heures.
- Les médecins de garde de la spécialité reçoivent un SMS, sans nom ni motif.
  La page d'attente se met à jour seule ; le patient peut annuler tant que
  personne n'a accepté.
- Le premier médecin qui accepte fixe l'heure. Le patient reçoit un SMS et
  paie dans les 15 minutes, comme pour un rendez-vous, au prix du type de
  consultation. Une fois payée, la consultation est confirmée et le médecin
  reçoit un SMS. Un paiement en retard reprend la consultation si l'heure est
  encore libre (RG-03).
- Personne n'a accepté à temps : la demande expire et le patient reçoit un
  SMS. Il n'a rien payé et peut choisir un créneau.
- Une seule demande du jour à la fois, 3 par jour au plus. Pas de réservation
  d'un créneau pendant qu'une demande du jour attend un médecin.

Côté médecin, menu **« Consultations du jour »** :

- **Garde** de 1, 2, 4 ou 8 heures : il reçoit alors un SMS à chaque nouvelle
  demande de sa spécialité. Sans garde, il voit quand même les demandes.
- Chaque demande montre le type, le mode, le prix et l'heure limite, jamais
  le nom ni le motif du patient. Le médecin choisit une heure libre de son
  agenda et accepte : au moins 20 minutes plus tard (le temps de payer),
  jamais sur un rendez-vous ou une absence, mais possible en dehors de ses
  plages. Le nom et le motif apparaissent ensuite dans son agenda.
- L'accueil de l'espace médecin compte les demandes en attente.

Tâche planifiée : `rdv:expirer-demandes-du-jour`, chaque minute.
Vérification dans deux vrais navigateurs (base de démonstration) :
`node tests/Navigateur/consultation-du-jour.mjs`.

À confirmer par le client (réglages de démonstration, section
`consultation_du_jour` de `config/doc-and-i.php`) :

- les délais proposés (1, 2, 4 heures), les durées de garde, 3 demandes par
  jour et par patient ;
- le prix : celui du type, sans supplément d'urgence ;
- l'annulation : les règles RG-04 restent les mêmes. Une consultation du jour
  annulée par le patient moins de 2 heures avant n'est donc pas remboursée ;
- un type « Certificat médical (voyage, visa) » à créer par l'administrateur
  (« Spécialités et tarifs »), avec son prix (la démonstration en crée un, à
  prix fictif).

## Mise en production

L'application s'héberge dans un datacenter professionnel en RDC, jamais sur un
serveur de bureau : la décision et ses raisons (cadre légal, sécurité) sont
dans [`docs/hebergement-et-securite.md`](docs/hebergement-et-securite.md), le
guide pas à pas dans [`deploiement/README.md`](deploiement/README.md).

- Pile de production : `docker-compose.production.yml` et
  `Dockerfile.production` (Caddy en HTTPS automatique, PHP-FPM, PostgreSQL,
  Redis avec mot de passe, coturn), toujours via `deploiement/medihome.sh`.
- Trois rôles PostgreSQL (`deploiement/postgres/roles.sql`) : l'application ne
  peut ni modifier la structure, ni désactiver les déclencheurs
  d'immuabilité ; les migrations passent par le rôle propriétaire
  (`php artisan migrate --database=pgsql_proprietaire`).
- `php artisan production:verifier` : contrôle de mise en production, lancé
  par les conteneurs avant de servir. Il refuse le debug, le HTTP, les
  secrets courts, le SMS « log », le paiement simulé, un rôle de base trop
  puissant, les comptes de démonstration et les migrations en attente.
- Sauvegardes chiffrées par clé publique (`age`), copie hors site (`rclone`),
  exercice de restauration mensuel.
- `deploiement/essai-production.sh` éprouve toute la pile avec des secrets
  jetables ; l'intégration continue le lance à chaque modification.

## Lancer les tests

```bash
docker compose run --rm tests
docker compose run --rm tests php artisan test --filter=Connexion
```

Les tests tournent sur PostgreSQL, dans la base `doc_and_i_test`, créée
automatiquement au premier démarrage du conteneur `db`. `phpunit.xml` impose
cette base et toutes les valeurs de test ; `tests/TestCase.php` refuse de
démarrer sur une base dont le nom ne finit pas par `_test`. La base de
l'application n'est jamais vidée par les tests.

## Modifier l'interface

Les écrans sont en Vue 3 avec Inertia (`resources/js/Pages`). Les fichiers
compilés sont versionnés dans `public/build` : le poste n'a pas besoin de npm
pour lancer l'application. Après une modification d'un écran :

```bash
npm install
npm run build
```

puis committer `public/build` avec la modification. L'intégration continue
vérifie que `public/build` correspond aux sources.

## Architecture

- Laravel 12, PHP 8.3, PostgreSQL 16, Redis 7 (sessions, cache, files).
- Interface patient : Vue 3 + Inertia, Tailwind, sans script ni police externe
  (politique de sécurité du contenu stricte).
- Services Docker : `app` (PHP-FPM), `worker` (files d'attente), `nginx`, `db`,
  `redis`, `tests` (à la demande).
- Intégration continue : `.github/workflows/doc-and-i.yml` à la racine du dépôt.

**Tout voir rapidement** (poste local seulement) : `docker compose exec app php artisan demo:preparer`
prépare des comptes du personnel activés (mot de passe `MediHome-demo-2026`, code
par `php artisan demo:code`) et des patients fictifs à toutes les étapes. Détails
et parcours pas à pas : `docs/scenario-demonstration.md`.

Règles de développement : voir `CLAUDE.md`.
