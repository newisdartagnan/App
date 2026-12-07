# Mettre MediHome en production

Guide pas à pas pour un serveur (machine virtuelle ou serveur en colocation)
dans un datacenter. Le choix de l'hébergement est expliqué dans
[`docs/hebergement-et-securite.md`](../docs/hebergement-et-securite.md).

> **Le service ne s'ouvrira pas aux patients** tant qu'un fournisseur SMS réel
> et un agrégateur de paiement ne sont pas branchés : le contrôle de mise en
> production refuse de démarrer. Tout le reste peut être installé dès
> maintenant.

## La pile

| Service | Rôle | Exposé |
| --- | --- | --- |
| `web` | Caddy : HTTPS automatique (Let's Encrypt), fichiers statiques | 80, 443 |
| `app` | PHP-FPM, l'application | non |
| `worker`, `scheduler` | Files d'attente, tâches planifiées | non |
| `db` | PostgreSQL 16 | non |
| `redis` | Sessions chiffrées, cache, files (mot de passe) | non |
| `turn` | coturn : relais des appels vidéo | 3478, 49160-49200/udp |
| `migration`, `outils`, `sauvegarde` | À la demande | non |

Trois rôles PostgreSQL ([`postgres/roles.sql`](postgres/roles.sql)) :

- `medihome_proprietaire` : possède les tables et sert **aux migrations
  seulement** ;
- `medihome_application` : le rôle de l'application. Il lit et écrit des
  lignes, mais ne peut ni modifier la structure, ni désactiver les
  déclencheurs qui rendent les documents signés non modifiables ;
- `medihome_sauvegarde` : lecture seule, pour les sauvegardes.

Toutes les commandes passent par `deploiement/medihome.sh`, depuis le dossier
`Hospistal/doc-and-i`.

## 1. Préparer le serveur

Ubuntu 24.04 LTS ; pour démarrer, 4 vCPU, 8 Go de mémoire, 100 Go de SSD et
une adresse IP publique. Un enregistrement DNS (A) du domaine doit pointer vers
cette adresse.

```bash
# Compte d'exploitation, connexion par clé SSH uniquement.
adduser exploitant && usermod -aG sudo exploitant
# Dans /etc/ssh/sshd_config : PasswordAuthentication no, PermitRootLogin no
systemctl restart ssh

# Pare-feu : SSH depuis les adresses de l'équipe seulement.
ufw default deny incoming && ufw default allow outgoing
ufw allow from <IP de l'équipe> to any port 22 proto tcp
ufw allow 80/tcp && ufw allow 443/tcp && ufw allow 443/udp
ufw allow 3478 && ufw allow 49160:49200/udp
ufw enable

# Mises à jour de sécurité automatiques, protection contre les essais de mot de passe.
apt install -y unattended-upgrades fail2ban
dpkg-reconfigure -plow unattended-upgrades

# Horloge exacte : indispensable aux codes TOTP du personnel.
timedatectl set-ntp true
```

> Docker publie ses ports sans passer par ufw : seuls `web` (80, 443) et
> `turn` sont publiés, la base et Redis ne le sont jamais.

Installer Docker Engine et le plugin Compose selon la documentation officielle
(<https://docs.docker.com/engine/install/ubuntu/>), puis récupérer le code :

```bash
sudo mkdir -p /srv/medihome && sudo chown exploitant /srv/medihome
git clone https://github.com/newisdartagnan/App.git /srv/medihome
cd /srv/medihome/Hospistal/doc-and-i
```

## 2. Les secrets

```bash
cp .env.production.example .env.production
cp .env.base.example .env.base
```

Remplir les deux fichiers ; générer chaque secret avec `openssl rand -hex 32`
et chaque mot de passe avec `openssl rand -hex 24`. La clé `APP_KEY` se génère
après la construction des images (étape 3) :

```bash
docker run --rm --entrypoint php medihome-app:courante artisan key:generate --show
```

**Clé des sauvegardes**, à créer sur un poste hors ligne, jamais sur le serveur :

```bash
age-keygen -o medihome-sauvegarde.key
```

- La ligne `# public key: age1...` va dans `SAUVEGARDE_CLE_PUBLIQUE`
  (`.env.base`) : avec elle, le serveur sait chiffrer, mais pas relire.
- Le fichier `medihome-sauvegarde.key` (clé privée) est gardé **hors ligne,
  en deux exemplaires** : un coffre et un gestionnaire de mots de passe.
  Perdue, les sauvegardes sont illisibles ; volée, elles deviennent
  lisibles.

Garder aussi hors ligne une copie chiffrée de `.env.production` et
`.env.base`. Les sauvegardes ne contiennent pas les secrets, et sans
`DOSSIER_SECRET_SIGNATURE` les documents signés restaurés paraîtraient
« altérés ».

## 3. Premier démarrage

```bash
deploiement/medihome.sh build
deploiement/medihome.sh up -d db redis
deploiement/medihome.sh run --rm migration
```

La base crée ses trois rôles au premier démarrage. Les migrations et les
données de référence passent par le rôle propriétaire.

Créer les comptes administrateurs (deux, à cause de la règle des « quatre
yeux ») :

```bash
deploiement/medihome.sh run --rm outils php artisan personnel:creer-compte --role=admin_fonctionnel \
  --email=<courriel> --telephone=<mobile> --nom=<NOM> --prenom=<Prénom>
```

Puis tout lancer :

```bash
deploiement/medihome.sh up -d
deploiement/medihome.sh ps
deploiement/medihome.sh logs app
```

Au démarrage, `app`, `worker` et `scheduler` lancent `php artisan
production:verifier`. Le journal de `app` liste chaque point (✔, ! ou ✘) et le
conteneur s'arrête tant qu'un point est bloquant. Pour relancer ce contrôle à
la main :

```bash
deploiement/medihome.sh run --rm outils php artisan production:verifier
```

## 4. Sauvegardes

Chaque nuit, depuis le cron de l'utilisateur `exploitant` (`crontab -e`) :

```cron
30 2 * * * cd /srv/medihome/Hospistal/doc-and-i && deploiement/medihome.sh run --rm sauvegarde >> /var/log/medihome-sauvegarde.log 2>&1
```

Chaque sauvegarde contient la base (`pg_dump`) et les fichiers déposés
(pièces jointes, photos, comptes rendus), chiffrés par `age`, avec leurs
empreintes. Elles sont gardées 7 jours sur le serveur.

**Copie hors site** (second datacenter) : décrire le stockage dans
`deploiement/sauvegarde/rclone.conf` (modèle : `rclone.conf.example`), puis
renseigner `SAUVEGARDE_DISTANT` dans `.env.base`. La copie est vérifiée après
chaque envoi et gardée 35 jours.

**Exercice de restauration, chaque mois.** Il restaure la dernière sauvegarde
dans une base temporaire et compare les tables, sans toucher à la
production. La clé privée est apportée le temps de l'exercice, puis
retirée :

```bash
deploiement/medihome.sh run --rm -v /chemin/medihome-sauvegarde.key:/cle/medihome.key:ro exercice-restauration
```

**Restauration réelle** (après un incident) : arrêter l'application, restaurer
avec le rôle propriétaire, relancer.

```bash
deploiement/medihome.sh stop app worker scheduler
deploiement/medihome.sh run --rm -e RESTAURATION_CONFIRMEE=oui \
  -v /chemin/medihome-sauvegarde.key:/cle/medihome.key:ro restauration restaurer.sh /sauvegardes/<horodatage>
deploiement/medihome.sh up -d
```

## 5. Mises à jour

```bash
git fetch && git checkout <version validée>
deploiement/medihome.sh build
deploiement/medihome.sh run --rm migration
deploiement/medihome.sh up -d
```

Lancer une sauvegarde juste avant la mise à jour. En cas de problème, revenir
à la version précédente du code. Si une migration a déjà tourné, restaurer
cette sauvegarde.

## 6. Exploitation courante

- **Supervision** : faire surveiller `https://<domaine>/up` par un service
  externe, toutes les minutes. Surveiller aussi l'espace disque et le journal
  des sauvegardes.
- **Certificat HTTPS** : Caddy l'obtient et le renouvelle seul ; les ports 80
  et 443 doivent rester ouverts.
- **Journaux** : `deploiement/medihome.sh logs -f app web`. Ils sont limités
  en taille, et les codes des QR codes y sont masqués.
- **Départ d'un membre du personnel** : le désactiver le jour même (espace
  administrateur, ou `personnel:desactiver` pour un administrateur).

**Rotation des secrets**

- Mots de passe de la base, de Redis, secret TURN : on peut les changer (base :
  `ALTER ROLE … PASSWORD`, puis le fichier `.env`, puis `up -d`).
- `APP_KEY` : elle chiffre les secrets TOTP du personnel. Pour la changer,
  placer l'ancienne clé dans `APP_PREVIOUS_KEYS`, sinon plus personne ne peut
  se connecter.
- `DOSSIER_SECRET_SIGNATURE` : **ne jamais la changer.** Une rotation passe
  par une nouvelle version du sceau (colonne `signature_version`).
- `PAIEMENT_SECRET_RAPPEL` : la changer en même temps que l'agrégateur.

**Violation de données** (accès non autorisé, vol, perte) :
1. isoler le serveur, en gardant les journaux ;
2. changer les secrets exposés ;
3. prévenir le délégué à la protection des données, puis l'Autorité de
   protection des données dans le délai prévu par le Code du numérique (à
   préciser avec le juriste) ;
4. informer les patients concernés.

## 7. Installation existante

Si les tables appartiennent déjà à un autre rôle (installation antérieure),
connecté en administrateur à la base :

```sql
REASSIGN OWNED BY ancien_role TO medihome_proprietaire;
```

Puis relancer `roles.sql` (voir son en-tête) pour rétablir les droits.

## 8. Essayer la pile sans rien installer en production

```bash
deploiement/essai-production.sh
```

Le script construit les images et monte une pile jetable (projet
`medihome-essai`, secrets générés). Il vérifie :
- les rôles et les migrations ;
- le refus d'une configuration dangereuse ;
- le HTTPS de bout en bout et les en-têtes de sécurité ;
- les limites du rôle de l'application ;
- une sauvegarde et sa restauration.

Il demande les ports 80 et 443 libres. L'intégration continue le lance à
chaque modification.
