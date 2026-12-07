#!/bin/sh
# MediHome — toutes les commandes de production passent par ce script :
#   deploiement/medihome.sh build | up -d | ps | logs -f app | run --rm migration ...
# Il lit les deux fichiers de secrets et le docker-compose.production.yml.
set -eu
cd "$(dirname "$0")/.."

for fichier in .env.production .env.base; do
    if [ ! -f "$fichier" ]; then
        echo "MediHome : $fichier absent. Le créer depuis $fichier.example (voir deploiement/README.md)." >&2
        exit 1
    fi
    # Secrets lisibles par l'exploitant seulement.
    chmod 600 "$fichier"
done
# Sans configuration hors site, un fichier vide (sinon Docker créerait un dossier).
[ -f deploiement/sauvegarde/rclone.conf ] || : > deploiement/sauvegarde/rclone.conf
chmod 600 deploiement/sauvegarde/rclone.conf
mkdir -p sauvegardes && chmod 700 sauvegardes

exec docker compose --env-file .env.production --env-file .env.base -f docker-compose.production.yml "$@"
