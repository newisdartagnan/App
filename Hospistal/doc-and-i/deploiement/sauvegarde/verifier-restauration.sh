#!/bin/sh
# MediHome — exercice de restauration (à faire chaque mois) : restaure la
# dernière sauvegarde dans une base TEMPORAIRE et compare le nombre de lignes
# des tables principales avec la base en service. Ne touche pas à la
# production. Une sauvegarde jamais restaurée n'est pas une sauvegarde.
#
# Variables : PGHOST, PGUSER/PGPASSWORD d'un rôle qui peut créer une base
# (l'administrateur PostgreSQL), PGDATABASE (base en service),
# SAUVEGARDE_CLE_PRIVEE (fichier de la clé privée age), SAUVEGARDE_RACINE.
set -eu
set -o pipefail 2>/dev/null || true

RACINE="${SAUVEGARDE_RACINE:-/sauvegardes}"
cle="${SAUVEGARDE_CLE_PRIVEE:?SAUVEGARDE_CLE_PRIVEE absente : chemin du fichier de clé privée age}"
production="${PGDATABASE:?PGDATABASE absente}"
essai="${production}_verification"

derniere=$(find "$RACINE" -mindepth 1 -maxdepth 1 -type d ! -name '*.partiel' | sort | tail -n 1)
[ -n "$derniere" ] || { echo "MediHome : aucune sauvegarde dans $RACINE." >&2; exit 1; }
echo "MediHome : exercice de restauration de $derniere"
( cd "$derniere" && sha256sum -c SHA256SUMS >/dev/null )

psql -v ON_ERROR_STOP=1 -q -d postgres -c "DROP DATABASE IF EXISTS \"$essai\"" -c "CREATE DATABASE \"$essai\""
trap 'psql -q -d postgres -c "DROP DATABASE IF EXISTS \"$essai\"" >/dev/null 2>&1 || true' EXIT

age --decrypt --identity "$cle" "$derniere/base.dump.age" \
    | pg_restore --no-owner --no-privileges --exit-on-error --single-transaction --dbname "$essai"
age --decrypt --identity "$cle" "$derniere/fichiers.tar.age" | tar -tf - > /dev/null

ecart=0
printf '%-28s %12s %12s\n' "table" "en service" "restaurée"
for table in users rendez_vous consultations notes_consultation ordonnances certificats_medicaux paiements factures resultats_examen acces_dossier; do
    en_service=$(psql -tAq -d "$production" -c "SELECT count(*) FROM $table")
    restauree=$(psql -tAq -d "$essai" -c "SELECT count(*) FROM $table")
    printf '%-28s %12s %12s\n' "$table" "$en_service" "$restauree"
    # Des lignes ont pu s'ajouter depuis la sauvegarde, jamais disparaître.
    [ "$restauree" -le "$en_service" ] || ecart=1
    [ "$restauree" -gt 0 ] || [ "$en_service" -eq 0 ] || ecart=1
done

if [ "$ecart" -ne 0 ]; then
    echo "MediHome : ÉCHEC de l'exercice, la sauvegarde ne correspond pas à la base." >&2
    exit 1
fi
echo "MediHome : exercice réussi, sauvegarde restaurable (base et archive des fichiers)."
