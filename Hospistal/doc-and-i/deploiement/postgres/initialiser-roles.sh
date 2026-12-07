#!/bin/sh
# MediHome — premier démarrage du conteneur db (base vide, docker-entrypoint-initdb.d) :
# crée les trois rôles de production (roles.sql). Les mots de passe viennent
# de .env.base, jamais du dépôt.
set -eu

for variable in MDP_PROPRIETAIRE MDP_APPLICATION MDP_SAUVEGARDE; do
    eval "valeur=\${$variable:-}"
    if [ "${#valeur}" -lt 16 ]; then
        echo "MediHome : $variable absent ou trop court (16 caractères au moins, voir .env.base.example)." >&2
        exit 1
    fi
done

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname postgres \
    -v base="$POSTGRES_DB" \
    -v mdp_proprietaire="$MDP_PROPRIETAIRE" \
    -v mdp_application="$MDP_APPLICATION" \
    -v mdp_sauvegarde="$MDP_SAUVEGARDE" \
    -f /medihome/roles.sql
echo "MediHome : rôles medihome_proprietaire, medihome_application et medihome_sauvegarde créés."
