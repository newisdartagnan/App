# Scénario de démonstration MediHome

Ce scénario parcourt tout ce qui fonctionne aujourd'hui : comptes, demande de
consultation, rendez-vous, paiement, caisse et remboursements. Il a été
déroulé en entier dans un navigateur sur une base neuve, sans erreur.

Aucun argent ne circule : le paiement est **simulé** (pilote « simulation »,
interdit hors du poste de développement). Aucun SMS n'est envoyé : chaque SMS
s'écrit dans le journal.

Durée : 20 à 30 minutes. Téléphone en main pour l'application
d'authentification (Google Authenticator, Microsoft Authenticator…).

## Démonstration express : tout voir en 5 minutes

Une seule commande prépare, sur le poste local seulement, des comptes du
personnel déjà activés et des données fictives à toutes les étapes :

```bash
docker compose exec app php artisan demo:preparer
```

- Personnel : <http://localhost:8097/personnel/connexion>, mot de passe
  `MediHome-demo-2026`, puis le code à 6 chiffres donné par
  `docker compose exec app php artisan demo:code` (valable 30 secondes).
  Comptes : `admin.demo`, `admin2.demo`, `medecin.demo`, `pediatre.demo`,
  `caisse1.demo`, `caisse2.demo` (tous `@doc-and-i.local`).
- Patients : <http://localhost:8097/connexion>, numéros `0810000101` (Grâce :
  consultation terminée hier avec note signée, ordonnance, certificat de
  repos et résumé à lire sur la page du rendez-vous, et une
  consultation qui commence dans 5 minutes), `0810000102` (Jean-Paul :
  remboursement à valider par la caisse), `0810000103` (Esther : pédiatrie
  demain). Le code SMS : `docker compose exec app tail -n 5 storage/logs/laravel.log`.

Chaque rôle a son espace : l'administrateur ne voit pas les dossiers
médicaux (secret médical) ; pour voir le dossier, connectez-vous en médecin
ou en patient. Une fenêtre de navigation privée par compte.

La suite de ce document détaille le parcours complet pas à pas.

## 0. Préparer (une fois)

Dans `Hospistal\doc-and-i` :

```bash
git pull origin main
docker compose up -d --build
```

Fenêtre « journal » à garder ouverte (codes SMS et SMS envoyés) :

```bash
docker compose exec app tail -f storage/logs/laravel.log
```

Comptes de démonstration déjà créés (données fictives) :

| Rôle | Compte |
| --- | --- |
| Médecin (médecine générale) | `medecin.demo@doc-and-i.local` |
| Médecin (pédiatrie) | `pediatre.demo@doc-and-i.local` |
| Caisse, agent 1 | `caisse1.demo@doc-and-i.local` |
| Caisse, agent 2 | `caisse2.demo@doc-and-i.local` |

Chaque compte du personnel s'active par un lien à usage unique (72 heures) :

```bash
docker compose exec app php artisan personnel:lien-activation medecin.demo@doc-and-i.local
docker compose exec app php artisan personnel:lien-activation caisse1.demo@doc-and-i.local
docker compose exec app php artisan personnel:lien-activation caisse2.demo@doc-and-i.local
```

Ouvrir chaque lien (remplacer l'adresse par `http://localhost:8097` si besoin) :
choisir un mot de passe (12 caractères au moins), scanner le QR code avec
l'application d'authentification, saisir le code à 6 chiffres, noter les
codes de récupération. **Une fenêtre de navigation privée par personne**
(patient, médecin, caisse 1, caisse 2) : chacun a sa propre session.

## 1. Le patient s'inscrit (CPT-01, CPT-02, CPT-04)

1. <http://localhost:8097> → « Commencer ».
2. Numéro `0812345679` → « Recevoir un code ». Le code est dans le journal
   (« MEDIHOME : votre code de connexion est … »).
3. Profil : nom, prénom, sexe, date de naissance → « Enregistrer ».
4. Consentement : cocher les deux cases → « J'accepte ».

**À montrer** : pas de mot de passe pour le patient ; le consentement est
horodaté et révocable.

## 2. Il demande une consultation et réserve (RDV-01 à RDV-05)

1. « Demander une consultation » : motif (« Toux et fièvre depuis trois
   jours »), puis répondre à **chaque** question de tri (« non »). Le bouton
   reste grisé tant qu'une question est sans réponse.
2. Choisir « Médecine générale », un type de consultation, « Voir les
   créneaux libres ».
3. Choisir un créneau **d'un autre jour** (plus de 24 h : remboursement total
   à l'annulation) → « Réserver ce créneau ».

**À montrer** : le créneau est bloqué 15 minutes en attente de paiement.
Répondre « oui » à une question d'alerte (douleur thoracique…) affiche à la
place la conduite d'urgence, sans rendez-vous.

## 3. Il paie (PAY-02 à PAY-05, RG-01, RG-02)

1. « Payer 10,00 USD » → M-Pesa, numéro prérempli → « Payer ».
2. Page d'attente : « Simuler : paiement réussi » (cadre « Simulation »).
3. Le rendez-vous passe à « confirmé ». SMS dans le journal :
   « MEDIHOME : paiement de 10,00 USD reçu (reçu FA-2026-000001)… ».
4. « Mes paiements » → télécharger le reçu en PDF.

**À montrer** : seul le message signé de l'opérateur confirme ; le navigateur
ne confirme rien. Un double clic ne débite qu'une fois. Le SMS ne contient
aucune donnée de santé.

## 4. Le médecin voit son agenda (RDV-04, CPT-05, CPT-06)

Fenêtre du médecin : <http://localhost:8097/personnel/connexion>, courriel,
mot de passe, code de l'application. « Agenda » : le rendez-vous confirmé,
avec le nom du patient et le motif. Montrer aussi « Disponibilités » et
« Absences ».

## 5. La caisse saisit le taux du jour (PAY-01)

Fenêtre caisse 1 : <http://localhost:8097/personnel/caisse> → « Taux du
jour » → `2850` → « Enregistrer le taux du jour ».

**À montrer** : bornes de 500 à 10 000 ; au-delà de 10 % d'écart avec la
veille, un second agent doit confirmer.

## 6. Second rendez-vous payé en francs congolais

Fenêtre patient : nouvelle demande (« Maux de tête »), réserver, « Payer » :
choisir **CDF** → 28 500 CDF au taux du jour → simuler le paiement réussi.

## 7. Le patient annule, la caisse rembourse (RG-04, PAY-07, PAY-08)

1. Patient : premier rendez-vous → « Annuler ce rendez-vous ». Le message
   annonce le remboursement total → « Oui, annuler ».
2. Caisse 1 : « Remboursements » → la demande (« Système, règle
   d'annulation ») → « Valider ». Elle part chez l'opérateur.
3. « Simuler : remboursement réussi ». SMS : « MEDIHOME : remboursement de
   10,00 USD envoyé sur votre compte M-Pesa. »
4. Patient : « Mes paiements » → l'avoir AV-… apparaît.

## 8. Geste commercial à quatre yeux (PAY-07)

1. Caisse 1 : « Remboursements » → chercher la facture en CDF (FA-…-000002)
   → montant `5000`, motif « Attente prolongée » → « Demander ».
   **Caisse 1 n'a pas de bouton « Valider » sur sa propre demande.**
2. Caisse 2 : « Remboursements » → « Valider » → « Simuler : remboursement
   réussi ».

## 9. Journal de caisse (PAY-09)

Caisse : « Journal » → totaux du jour **par devise** (USD et CDF jamais
additionnés), par moyen de paiement et par médecin. « Factures » : recherche
par numéro, PDF.

## 10. Visite à domicile

Préparé par `demo:preparer` : la généraliste (Dr MUKENDI) se déplace, et trois
communes sont ouvertes à 5,00 USD de déplacement (frais fictifs) : Gombe,
Lemba, Limete.

1. Patient : demander une consultation de médecine générale, puis, sur la
   page des créneaux, choisir **« À domicile »**, la commune, l'adresse et un
   repère. Moins d'heures sont proposées : le médecin garde 30 minutes de
   trajet avant et après chaque visite.
2. Payer : le prix comprend le déplacement (10,00 + 5,00 USD) ; le reçu
   détaille la part du déplacement.
3. Médecin : l'agenda montre l'adresse, le repère et le numéro du patient.
   « Ouvrir la visite », puis **« Je suis chez le patient »** : la
   consultation commence (pas de vidéo).
4. Après la fin, le patient répond sur la page du rendez-vous : « Le médecin
   est-il bien venu chez vous ? ».

**À montrer** : l'adresse n'est dans aucun SMS ; l'administrateur ouvre ou
ferme une commune et fixe ses frais (« Visites à domicile »), et coche, sur la
fiche d'un médecin, « Fait des visites à domicile ». Chaque changement est au
journal.

## 11. Consultation du jour (sans rendez-vous)

Préparé par `demo:preparer` : la généraliste (Dr MUKENDI) est de garde pour
12 heures, et le type « Certificat médical (voyage, visa) » est proposé (prix
fictif).

1. Patient (par exemple Jean-Paul, 0810000102) : demander une consultation
   (motif : « certificat pour un visa »), choisir **Médecine générale**, le
   type « Certificat médical (voyage, visa) », puis **« Aujourd'hui, au plus
   vite »**. Choisir le téléphone ou la vidéo, et « Dans les 2 heures ».
2. La page d'attente se met à jour seule. Dans `storage/logs/laravel.log` :
   le SMS envoyé au médecin, sans nom ni motif.
3. Médecin : menu **« Consultations du jour »**. La demande montre le type,
   le mode et l'heure limite, pas le patient. Choisir une heure, puis
   **« Accepter »**.
4. Patient : la page d'attente mène d'elle-même au rendez-vous ; payer dans
   les 15 minutes. Le médecin reçoit un SMS : la consultation est confirmée.

**À montrer** : sans médecin de garde (« Arrêter ma garde »), le bouton du
patient est désactivé ; si personne n'accepte avant l'heure limite, la demande
expire et le patient, qui n'a rien payé, est prévenu par SMS.

Vérification automatique dans deux navigateurs :
`node tests/Navigateur/consultation-du-jour.mjs`.

## Ce qui ne se montre pas encore

- **Reversement des honoraires** : il porte sur des jours clos (au plus tard
  la veille) et des consultations dont l'heure est passée. Il se montre le
  lendemain d'une consultation payée.
- **Rapprochement** : tâche de nuit (`php artisan paiement:rapprocher`) ;
  avec la simulation, il ne trouve normalement aucun écart.
- **Pas encore construits** : la consultation vidéo, le dossier médical,
  l'ordonnance et les résultats, le laboratoire, l'espace administrateur.
