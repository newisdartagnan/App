# Tenue en charge : des pages fluides quel que soit le volume

Un hôpital accumule des années de dossiers. Une page qui répond en 0,1 s avec
cent patients peut figer avec cent mille. Ce document dit comment DPI-RDC
reste fluide, et comment le vérifier sur votre serveur.

## Ce qui a été vérifié

Base de test remplie avec **100 000 patients et 300 000 passages** (trois ans
d'activité d'un grand hôpital : 300 000 factures, 600 000 lignes de facture,
150 000 examens, 100 000 ordonnances, 300 000 mouvements de stock), puis
chaque page GET de l'application chronométrée (148 pages).

| Page | Avant | Après |
|---|---|---|
| Recouvrement | plus de 2 min | 1,5 s |
| Caisse (factures en attente) | 33 s | 0,08 s |
| Urgences | 32 s, puis erreur | 0,06 s |
| Mon temps / temps d'un agent | 37 s | 1,4 s |
| Analyse de l'attente | 19 s | 1,4 s |
| Ordonnances (pharmacie) | 10 s, puis erreur | 0,13 s |
| Rapport SNIS du mois | 8,8 s | 3,1 s |
| Statistiques du mois | 7,6 s | 0,5 s |
| Statistiques d'une année, comparée à la précédente | — | 0,3 à 2,3 s selon l'onglet |
| Recherche globale | 1,3 s | 0,1 s |

Les autres pages répondent en moins de 0,4 s (médiane : 72 ms).

## Ce qui a été corrigé

- **Index manquants.** PostgreSQL n'indexe pas les clés étrangères de
  lui-même : lignes d'une facture, paiements, factures d'un patient,
  ordonnances d'une consultation, examens d'une visite… (migration
  `2026_11_30_000001_index_tenue_en_charge`). Index trigrammes pour les
  recherches par nom, dossier, n° de facture ou de bon.
- **Une requête par ligne (« N+1 »).** L'analyse de l'attente, le temps des
  agents et le SNIS lançaient une requête par séjour : tout se charge
  désormais d'un coup.
- **Listes sans limite.** La caisse se lit par pages de 50 avec une
  recherche ; la pharmacie montre les 100 ordonnances les plus récentes de
  chaque file (avec le total) ; les urgences ne chargent que les passages
  ouverts et les 20 derniers terminés.
- **Dates.** `whereDate()` empêchait l'usage des index de date ; remplacé
  par `whereJour()` (un intervalle) sur les grandes tables.
- **Réglages.** Un réglage jamais saisi relançait une requête à chaque
  lecture (93 fois sur la page Recouvrement) : il est maintenant mis en
  cache comme les autres.

Un test automatique (`tests/Feature/TenueEnChargeTest.php`) remplit la base
puis vérifie que le nombre de requêtes de chaque page lourde **ne grandit
pas** avec le volume : une régression est détectée avant d'arriver en
production.

## Plusieurs postes en même temps

L'image PHP officielle ne lance que **5 processus** : dès que 5 requêtes
tournent (un rapport, une impression), tous les autres postes attendent.
Le pool est maintenant de **24 processus** (`docker/php/zz-dpi-pool.conf`),
avec OPcache réglé (`docker/php/dpi-performance.ini`), et PostgreSQL reçoit
une mémoire de travail adaptée (`docker-compose.yml`).

Mesure avec **20 postes simultanés** enchaînant des pages au hasard (dont
les statistiques et le recouvrement), sur un serveur de 4 processeurs :

| Processus PHP | Requêtes/s | Pages courantes, médiane | Pages courantes, 95 % |
|---|---|---|---|
| 1 | 3,4 | 5,7 s | 9,2 s |
| 4 (≈ ancienne limite de 5) | 11,1 | 1,25 s | 3,1 s |
| 16 | 11,5 | 0,43 s | 1,06 s |

Le débit plafonne avec le nombre de processeurs, mais un rapport lourd ne
bloque plus les autres postes : la page du guichet reste rapide pendant que
la direction consulte ses statistiques.

Réglages dans le `.env` (après modification : `docker compose up -d --build`) :

| Variable | Défaut | Règle |
|---|---|---|
| `PHP_FPM_MAX_CHILDREN` | 24 | ~60 Mo par processus : 24 ≈ 1,5 Go |
| `PG_SHARED_BUFFERS` | 512MB | ~1/4 de la RAM du serveur |
| `PG_EFFECTIVE_CACHE_SIZE` | 1536MB | ~3/4 de la RAM du serveur |
| `PG_WORK_MEM` | 16MB | mémoire par tri ou regroupement |

Exemples : serveur de 4 Go → 24 / 512MB / 1536MB (défauts) ; serveur de
8 Go → 40 / 1GB / 4GB ; serveur de 16 Go → 60 / 2GB / 10GB.

## Vérifier sur votre propre base de test

**Jamais sur la base de production.** Sur une copie :

```bash
docker compose exec app php artisan dpi:generer-volume --patients=100000
```

La commande refuse de tourner quand `APP_ENV=production`. Elle ajoute des
patients dont le dossier commence par `V` : une base de test se jette
ensuite simplement (`migrate:fresh --seed`).
