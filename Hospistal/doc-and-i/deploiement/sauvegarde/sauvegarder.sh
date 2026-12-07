#!/bin/sh
# MediHome — sauvegarde chiffrée de la base et des fichiers (pièces jointes,
# photos de la messagerie, comptes rendus d'examens), puis copie hors site.
#
# Chiffrement « age » avec la CLÉ PUBLIQUE seulement : le serveur sait
# chiffrer, pas déchiffrer. Un serveur volé ou piraté ne livre donc pas les
# sauvegardes. La clé privée est gardée hors ligne (deploiement/README.md).
#
# Variables : PGHOST, PGDATABASE, PGUSER (medihome_sauvegarde, lecture seule),
# PGPASSWORD, SAUVEGARDE_CLE_PUBLIQUE (age1...), SAUVEGARDE_DISTANT (remote
# rclone, ex. « distant:medihome-sauvegardes », facultatif),
# SAUVEGARDE_JOURS_LOCAL (7), SAUVEGARDE_JOURS_DISTANT (35).
set -eu
set -o pipefail 2>/dev/null || true

: "${SAUVEGARDE_CLE_PUBLIQUE:?SAUVEGARDE_CLE_PUBLIQUE absente : clé publique age (age1...) des sauvegardes}"
: "${PGDATABASE:?PGDATABASE absente}"
RACINE="${SAUVEGARDE_RACINE:-/sauvegardes}"
STOCKAGE="${SAUVEGARDE_STOCKAGE:-/stockage}"
JOURS_LOCAL="${SAUVEGARDE_JOURS_LOCAL:-7}"
JOURS_DISTANT="${SAUVEGARDE_JOURS_DISTANT:-35}"

umask 077
horodatage=$(date -u +%Y%m%dT%H%M%SZ)
partiel="$RACINE/$horodatage.partiel"
final="$RACINE/$horodatage"
mkdir -p "$partiel"
trap 'rm -rf "$partiel"' EXIT

echo "MediHome : sauvegarde $horodatage"

# 1. Base : instantané cohérent (pg_dump travaille dans une seule transaction).
pg_dump --format=custom --compress=6 --no-owner --no-privileges \
    | age --encrypt --recipient "$SAUVEGARDE_CLE_PUBLIQUE" --output "$partiel/base.dump.age"

# 2. Fichiers déposés (storage/app), dossier vide accepté.
tar -C "$STOCKAGE" -cf - . \
    | age --encrypt --recipient "$SAUVEGARDE_CLE_PUBLIQUE" --output "$partiel/fichiers.tar.age"

# 3. Empreintes (contrôle d'intégrité avant restauration) et description.
( cd "$partiel" && sha256sum base.dump.age fichiers.tar.age > SHA256SUMS )
{
    echo "date_utc=$horodatage"
    echo "base=$PGDATABASE"
    echo "pg_dump=$(pg_dump --version)"
    echo "taille_base_octets=$(wc -c < "$partiel/base.dump.age")"
    echo "taille_fichiers_octets=$(wc -c < "$partiel/fichiers.tar.age")"
} > "$partiel/DESCRIPTION"

mv "$partiel" "$final"
trap - EXIT
echo "MediHome : sauvegarde locale écrite dans $final"

# 4. Copie hors site (second datacenter), vérifiée.
if [ -n "${SAUVEGARDE_DISTANT:-}" ]; then
    rclone copy "$final" "$SAUVEGARDE_DISTANT/$horodatage" --immutable
    rclone check "$final" "$SAUVEGARDE_DISTANT/$horodatage" --one-way
    echo "MediHome : copie hors site vérifiée ($SAUVEGARDE_DISTANT/$horodatage)"
    rclone delete "$SAUVEGARDE_DISTANT" --min-age "${JOURS_DISTANT}d"
    rclone rmdirs "$SAUVEGARDE_DISTANT" --leave-root
else
    echo "MediHome : ATTENTION, aucune copie hors site (SAUVEGARDE_DISTANT vide)." >&2
fi

# 5. Rétention locale ; sauvegardes interrompues effacées.
find "$RACINE" -mindepth 1 -maxdepth 1 -type d -name '*.partiel' -exec rm -rf {} +
find "$RACINE" -mindepth 1 -maxdepth 1 -type d -mtime +"$JOURS_LOCAL" -exec rm -rf {} +
echo "MediHome : sauvegarde terminée."
