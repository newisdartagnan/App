# Hébergement et sécurité de MediHome : quelle approche ?

Décembre 2026. Ce document répond à la question « ERP ou hébergement cloud ? »
et fixe l'approche de sécurité de MediHome. Le guide pas à pas est dans
[`deploiement/README.md`](../deploiement/README.md).

## 1. Ce n'est pas « ERP ou cloud »

Un **ERP** est un *type de logiciel* : la gestion intégrée d'un établissement
(comptabilité, stock, paie, achats). Ce n'est pas un mode d'hébergement.
MediHome n'est pas un ERP : c'est une plateforme de téléconsultation. Elle
pourra plus tard envoyer ses factures ou ses reversements vers l'ERP comptable
du client, par export.

La vraie question est donc : **où tourne le serveur, et qui le protège ?**

| | Serveur dans vos bureaux | Datacenter en RDC (cloud ou colocation) | Cloud à l'étranger |
| --- | --- | --- | --- |
| Joignable par les patients 24 h/24 | Non (une seule ligne internet, coupures) | **Oui** | Oui |
| Électricité, climatisation, accès physique | À votre charge | **Assurés (Tier III)** | Assurés |
| Données de santé restent en RDC | Oui | **Oui** | Non : transfert à faire autoriser |
| Sauvegarde dans un second lieu | À organiser | **Second datacenter à Kinshasa** | Oui |
| Compétences d'exploitation | Toutes à vous | Partagées | Partagées |

## 2. Recommandation

**Héberger MediHome dans un datacenter professionnel situé en RDC**, sur une
machine virtuelle (cloud local) ou un serveur en colocation. Ne pas
l'héberger dans les bureaux, et ne pas confier les données de santé à un
cloud étranger sans l'accord écrit d'un juriste congolais et, le cas échéant,
de l'Autorité de protection des données.

Pourquoi :

1. **MediHome vit sur internet.** Les patients consultent depuis leur
   téléphone, les médecins de chez eux. L'agrégateur de paiement rappelle le
   serveur, les laboratoires y déposent les résultats et les pharmaciens
   vérifient les ordonnances par QR code. Un serveur de bureau, avec une
   seule ligne, les coupures de courant et sans garde de nuit, serait
   souvent injoignable et plus facile à voler qu'à protéger.
2. **Le cadre légal pousse à garder les données en RDC.** Le Code du
   numérique (ordonnance-loi n° 23/010 du 13 mars 2023) classe les données de
   santé parmi les données sensibles. Plusieurs lectures du texte y voient
   un principe de stockage et d'hébergement des données personnelles en RDC
   (article 201 dans les versions consultées). Selon d'autres analyses, le
   texte n'impose pas explicitement des serveurs en RDC, mais les transferts
   vers l'étranger ne sont permis que vers un pays au niveau de protection
   jugé adéquat, ou avec une autorisation. Dans les deux cas, héberger en RDC
   évite le problème. **À faire valider par un juriste** sur le texte officiel
   publié au Journal officiel : nous n'avons pas pu le consulter
   directement.
3. **Kinshasa a désormais deux datacenters certifiés Tier III** et neutres
   vis-à-vis des opérateurs : Raxio DRC1 (Limete) et OADC Texaf Digital. On
   peut mettre le serveur principal dans l'un et les sauvegardes chiffrées dans
   l'autre. Les données restent en RDC, dans deux lieux distincts.

À demander aux deux datacenters : la liste des fournisseurs de cloud (machines
virtuelles) installés chez eux, sinon un devis de colocation pour un serveur.
Exiger par contrat : la localisation des données en RDC, la confidentialité,
l'accès physique tracé, la restitution des données en fin de contrat
(réversibilité) et un délai d'intervention.

**Dimensionnement de départ** : 4 processeurs virtuels, 8 Go de mémoire,
100 Go de disque SSD, une adresse IP publique, Ubuntu 24.04 LTS. C'est
suffisant pour le pilote. Les appels vidéo passent en pair à pair et ne
chargent le serveur que lorsque le relais TURN est nécessaire.

> Pour **dpi-rdc** (dossier patient utilisé *à l'intérieur* d'un hôpital), la
> réponse est différente : un serveur sur place, qui continue de fonctionner
> pendant une coupure d'internet, et une sauvegarde chiffrée envoyée chaque
> nuit dans un datacenter de Kinshasa (approche hybride).

## 3. La sécurité ne dépend pas que du lieu

L'hébergement n'est qu'une couche. Voici ce qui protège MediHome, et ce qui
reste à faire :

| Couche | Déjà en place | Livré avec ce lot | Reste à faire |
| --- | --- | --- | --- |
| Application | Rôles et relation de soin vérifiés côté serveur, code SMS pour les patients, mot de passe et TOTP pour le personnel, journal des accès au dossier, documents signés et non modifiables, CSP stricte, limites de débit | — | Test d'intrusion par un tiers avant l'ouverture |
| Base de données | Déclencheurs d'immuabilité | **Trois rôles** : propriétaire (migrations), application (lignes seulement : ne peut ni modifier la structure ni désactiver les déclencheurs), sauvegarde (lecture seule) | — |
| Réseau | — | **HTTPS automatique** (Let's Encrypt), HTTP redirigé, base et Redis jamais exposés, Redis avec mot de passe, **TURN** qui refuse de relayer vers le réseau interne | Pare-feu du serveur (guide) |
| Démarrage | Refus du SMS « log » et du paiement simulé en production | **Contrôle de mise en production** : le service ne démarre pas si un réglage est dangereux (debug, HTTP, secret court, rôle trop puissant, comptes de démonstration, migrations en attente…) | — |
| Sauvegardes | — | **Chiffrées** avec une clé publique (le serveur ne peut pas les lire), copie hors site vérifiée, rétention, **exercice de restauration** | Lancer l'exercice chaque mois |
| Exploitation | — | Images figées et reproductibles, code en lecture seule pour PHP, journaux sans codes de QR, guide pas à pas, essai automatique de toute la pile par l'intégration continue | Supervision externe de `/up`, procédure de départ du personnel |
| Organisation | Consentement horodaté et révocable | — | Délégué à la protection des données, déclaration ou autorisation auprès de l'Autorité de protection des données, procédure en cas de violation de données |

## 4. Avant d'ouvrir le service aux patients

Le contrôle de mise en production (`php artisan production:verifier`) refuse
aujourd'hui de démarrer pour deux raisons qui ne dépendent pas de
l'hébergement :

1. **Aucun fournisseur SMS réel n'est branché.** Pour Airtel IQ, il faut la
   documentation de l'API d'Airtel Business RDC, un compte de test et
   l'identifiant d'expéditeur « MEDIHOME ».
2. **Aucun agrégateur de paiement n'est branché.** Il faut choisir
   l'agrégateur et obtenir son contrat et sa documentation.

S'y ajoutent l'avis juridique sur l'hébergement, le nom de domaine, le contrat
avec le datacenter et la désignation d'un responsable des sauvegardes, qui
garde la clé privée hors ligne.

## Sources

- [Code du numérique, RDC (texte reproduit par droitnumerique.cd)](https://droitnumerique.cd/wp-content/uploads/2024/08/Code-du-numerique-I-RD-Congo.pdf)
- [Ordonnance-loi du 13 mars 2023 portant Code du numérique (droitcongolais.info)](https://droitcongolais.info/files/971.03.23-Ordonnance-loi-du-12-mars-2023_Code-du-numerique.pdf)
- [« La protection des données personnelles en RDC » (droitcongolais.be)](https://www.droitcongolais.be/Doctrine.textes/Decon/Numerique/LaprotectiondesdonneespersonnellesenRDC.pdf)
- [Département d'État américain, climat d'investissement 2025 : RDC (transferts de données)](https://www.state.gov/reports/2025-investment-climate-statements/democratic-republic-of-the-congo)
- [DLA Piper, lois de protection des données : RDC](https://www.dlapiperdataprotection.com/index.html?t=law&c=CD)
- [Raxio inaugure un datacenter Tier III à Kinshasa (DatacenterDynamics)](https://datacenterdynamics.com/en/news/raxio-group-inaugurates-30m-data-center-in-democratic-republic-of-the-congo)
- [Raxio : certification Tier III de l'installation construite (Business Wire, janvier 2025)](https://www.businesswire.com/news/home/20250131357411/en)
- [OADC lance un datacenter en RDC (DatacenterDynamics)](https://datacenterdynamics.com/en/news/oadc-launches-data-center-in-dr-congo)
