#!/bin/sh
# MediHome — démarrage d'un conteneur de production (app, worker, scheduler,
# migration, outils). Aucun .env dans l'image : la configuration vient des
# variables d'environnement (env_file du docker-compose.production.yml).
set -e
cd /var/www

# Caches de configuration, d'événements, de routes et de vues, construits avec
# les variables de CE conteneur.
php artisan optimize --quiet

# Services ouverts aux patients (app, worker, scheduler) : contrôle de mise en
# production. Un point bloquant (debug, HTTP, secret court, SMS « log »,
# paiement simulé, rôle de base trop puissant, comptes de démonstration...)
# arrête le conteneur avant qu'il ne serve quoi que ce soit.
if [ "${MEDIHOME_CONTROLE_PRODUCTION:-0}" = "1" ]; then
    if ! php artisan production:verifier; then
        echo "MediHome : démarrage refusé, corriger les points bloquants ci-dessus." >&2
        exit 1
    fi
fi

exec "$@"
