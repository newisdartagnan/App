#!/bin/sh
# MediHome — restauration d'une sauvegarde (base et fichiers). DESTRUCTIF :
# remplace le contenu de la base PGDATABASE et de /stockage.
#
#   restaurer.sh <dossier de sauvegarde>
#
# Variables : PGHOST, PGDATABASE, PGUSER (medihome_proprietaire), PGPASSWORD,
# SAUVEGARDE_CLE_PRIVEE (fichier de la clé privée age, monté le temps de la
# restauration), RESTAURATION_CONFIRMEE=oui, RESTAURER_FICHIERS=non pour ne
# restaurer que la base.
set -eu
set -o pipefail 2>/dev/null || true

dossier="${1:?Indiquer le dossier de la sauvegarde à restaurer}"
cle="${SAUVEGARDE_CLE_PRIVEE:?SAUVEGARDE_CLE_PRIVEE absente : chemin du fichier de clé privée age}"
STOCKAGE="${SAUVEGARDE_STOCKAGE:-/stockage}"
: "${PGDATABASE:?PGDATABASE absente}"

if [ "${RESTAURATION_CONFIRMEE:-}" != "oui" ]; then
    echo "MediHome : la restauration remplace la base « $PGDATABASE » et les fichiers. Relancer avec RESTAURATION_CONFIRMEE=oui." >&2
    exit 2
fi
[ -r "$cle" ] || { echo "MediHome : clé privée illisible ($cle)." >&2; exit 1; }

# 1. Intégrité : aucune restauration d'un fichier abîmé ou modifié.
( cd "$dossier" && sha256sum -c SHA256SUMS )

# 2. Base : une seule transaction ; en cas d'erreur, rien n'est changé.
age --decrypt --identity "$cle" "$dossier/base.dump.age" \
    | pg_restore --clean --if-exists --no-owner --no-privileges --exit-on-error --single-transaction --dbname "$PGDATABASE"
echo "MediHome : base « $PGDATABASE » restaurée depuis $dossier"

# 3. Fichiers.
if [ "${RESTAURER_FICHIERS:-oui}" = "oui" ]; then
    age --decrypt --identity "$cle" "$dossier/fichiers.tar.age" | tar -C "$STOCKAGE" -xf -
    echo "MediHome : fichiers restaurés dans $STOCKAGE"
fi
