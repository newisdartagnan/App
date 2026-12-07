#!/bin/bash
# MediHome — essai complet de la pile de PRODUCTION, avec des secrets jetables,
# sous un nom de projet séparé (medihome-essai) : ne touche jamais une vraie
# installation. Lancé par l'intégration continue ; en local : ports 80 et 443
# libres, Docker démarré.
#
#   deploiement/essai-production.sh
#
# Vérifie : construction des images, création des rôles PostgreSQL, migrations
# par le rôle propriétaire, refus de démarrer d'une configuration de
# démonstration, HTTPS de bout en bout (Caddy -> PHP-FPM -> base -> Redis),
# en-têtes de sécurité, limites du rôle de l'application, sauvegarde chiffrée
# et exercice de restauration.
set -euo pipefail
cd "$(dirname "$0")/.."

tmp=$(mktemp -d)
projet=medihome-essai
dc() {
    MEDIHOME_ENV_PRODUCTION="$tmp/production.env" MEDIHOME_SAUVEGARDES="$tmp/sauvegardes" MEDIHOME_RCLONE_CONF="$tmp/rclone.conf" \
        docker compose -p "$projet" --env-file "$tmp/production.env" --env-file "$tmp/base.env" \
        -f docker-compose.production.yml -f "$tmp/recette.yml" "$@"
}
nettoyer() {
    dc down -v --remove-orphans >/dev/null 2>&1 || true
    # Les sauvegardes sont écrites par le conteneur (root) : un conteneur les efface.
    docker run --rm -v "$tmp:/nettoyage" --entrypoint sh "medihome-sauvegarde:courante" \
        -c 'rm -rf /nettoyage/sauvegardes' >/dev/null 2>&1 || true
    rm -rf "$tmp" || true
}
trap nettoyer EXIT
echec() { echo "ÉCHEC : $*" >&2; exit 1; }
etape() { echo; echo "== $*"; }
h() { openssl rand -hex "$1"; }

etape "Secrets jetables"
mkdir -p "$tmp/sauvegardes"
: > "$tmp/rclone.conf"
sed -e "s#^APP_KEY=.*#APP_KEY=base64:$(openssl rand -base64 32)#" \
    -e "s#medihome.example.cd#localhost#g" \
    -e "s#^MEDIHOME_EMAIL_TLS=.*#MEDIHOME_EMAIL_TLS=essai@example.org#" \
    -e "s#^DB_PASSWORD=.*#DB_PASSWORD=$(h 20)#" \
    -e "s#^REDIS_PASSWORD=.*#REDIS_PASSWORD=$(h 20)#" \
    -e "s#^SMS_DRIVER=.*#SMS_DRIVER=log#" \
    -e "s#^PAIEMENT_FOURNISSEUR=.*#PAIEMENT_FOURNISSEUR=simulation#" \
    -e "s#^PAIEMENT_SECRET_RAPPEL=.*#PAIEMENT_SECRET_RAPPEL=$(h 32)#" \
    -e "s#^DOSSIER_SECRET_SIGNATURE=.*#DOSSIER_SECRET_SIGNATURE=$(h 32)#" \
    -e "s#^DOC_AND_I_COMMISSION_POURCENT=.*#DOC_AND_I_COMMISSION_POURCENT=20#" \
    -e "s#^TLC_TURN_SECRET=.*#TLC_TURN_SECRET=$(h 32)#" \
    .env.production.example > "$tmp/production.env"
ecrire_base() {
    sed -e "s#^POSTGRES_ADMIN_PASSWORD=.*#POSTGRES_ADMIN_PASSWORD=$admin#" \
        -e "s#^DB_PROPRIETAIRE_PASSWORD=.*#DB_PROPRIETAIRE_PASSWORD=$proprietaire#" \
        -e "s#^DB_SAUVEGARDE_PASSWORD=.*#DB_SAUVEGARDE_PASSWORD=$sauvegarde#" \
        -e "s#^SAUVEGARDE_CLE_PUBLIQUE=.*#SAUVEGARDE_CLE_PUBLIQUE=$1#" \
        .env.base.example > "$tmp/base.env"
}
admin=$(h 20); proprietaire=$(h 20); sauvegarde=$(h 20)
ecrire_base "age1provisoire"
# Recette : l'application démarre malgré SMS « log » et paiement simulé, pour
# éprouver la pile ; le refus de la production est vérifié à part.
cat > "$tmp/recette.yml" <<'EOF'
services:
  app: {environment: {APP_ENV: staging, MEDIHOME_CONTROLE_PRODUCTION: "0"}}
  worker: {environment: {APP_ENV: staging, MEDIHOME_CONTROLE_PRODUCTION: "0"}}
  scheduler: {environment: {APP_ENV: staging, MEDIHOME_CONTROLE_PRODUCTION: "0"}}
EOF

etape "Construction des images"
if [ "${MEDIHOME_ESSAI_SANS_CONSTRUCTION:-0}" = "1" ]; then
    echo "Images déjà construites réutilisées (MEDIHOME_ESSAI_SANS_CONSTRUCTION=1)."
else
    dc build app web sauvegarde
fi

etape "Clé de sauvegarde (age)"
docker run --rm --entrypoint age-keygen "medihome-sauvegarde:courante" > "$tmp/cle-privee.txt" 2>/dev/null
cle_publique=$(grep -o 'age1[0-9a-z]*' "$tmp/cle-privee.txt" | head -n 1)
[ -n "$cle_publique" ] || echec "clé age non générée"
ecrire_base "$cle_publique"

etape "Base, rôles et migrations (rôle propriétaire)"
dc up -d --wait db redis
dc logs db | grep -q "rôles medihome_proprietaire, medihome_application et medihome_sauvegarde créés" || echec "rôles PostgreSQL non créés"
dc run --rm migration

etape "Une configuration de démonstration ne démarre pas en production"
if sortie=$(dc run --rm -e APP_ENV=production -e MEDIHOME_CONTROLE_PRODUCTION=1 outils true 2>&1); then
    echo "$sortie"; echec "le contrôle de mise en production aurait dû refuser"
fi
echo "$sortie" | grep -q "✘ Fournisseur SMS" || echec "SMS « log » non signalé"
echo "$sortie" | grep -q "✘ Agrégateur de paiement" || echec "paiement simulé non signalé"
echo "$sortie" | grep -q "✔ Rôle PostgreSQL de l'application" || { echo "$sortie"; echec "le rôle de l'application devrait être restreint"; }
echo "Refus constaté (SMS, paiement), rôle de base restreint accepté."

etape "HTTPS de bout en bout"
dc up -d app worker scheduler web
for _ in $(seq 1 40); do
    [ "$(curl -sk -o /dev/null -w '%{http_code}' https://localhost/up)" = "200" ] && break
    sleep 2
done
[ "$(curl -sk -o /dev/null -w '%{http_code}' https://localhost/up)" = "200" ] || { dc logs app web | tail -50; echec "https://localhost/up ne répond pas"; }
[ "$(curl -s -o /dev/null -w '%{http_code}' http://localhost/connexion)" = "308" ] || echec "HTTP n'est pas redirigé vers HTTPS"
[ "$(curl -sk -o /dev/null -w '%{http_code}' https://localhost/.env)" = "404" ] || echec "/.env servi"
entetes=$(curl -sk -D - -o /dev/null https://localhost/connexion)
for entete in "strict-transport-security: max-age=31536000" "content-security-policy: default-src 'self'" "x-frame-options: DENY"; do
    echo "$entetes" | grep -qi "^$entete" || echec "en-tête absent : $entete"
done
echo "$entetes" | grep -i "^set-cookie: medihome-session" | grep -qi "secure; httponly" || echec "cookie de session sans secure/httponly"
if echo "$entetes" | grep -qi "^server:"; then echec "en-tête Server présent"; fi
echo "HTTPS, redirection, en-têtes et cookies conformes."

etape "Limites du rôle de l'application"
mdp_app=$(grep '^DB_PASSWORD=' "$tmp/production.env" | cut -d= -f2)
refus=$(dc exec -T -e PGPASSWORD="$mdp_app" db psql -h 127.0.0.1 -U medihome_application -d medihome -tAc "ALTER TABLE ordonnances DISABLE TRIGGER USER" 2>&1 || true)
echo "$refus" | grep -q "must be owner" || echec "le rôle de l'application peut désactiver les déclencheurs : $refus"
echo "Le rôle de l'application ne peut ni modifier la structure ni désactiver les déclencheurs."

etape "Sauvegarde chiffrée et exercice de restauration"
dc exec -T app sh -c 'echo "fichier d essai" > /var/www/storage/app/private/essai.txt'
dc run --rm sauvegarde
dc run --rm -v "$tmp/cle-privee.txt:/cle/medihome.key:ro" exercice-restauration

etape "Restauration réelle (base et fichiers)"
# Le fichier disparaît après la sauvegarde : la restauration doit le ramener.
dc exec -T app rm -f /var/www/storage/app/private/essai.txt
dc stop app worker scheduler
derniere=$(ls "$tmp/sauvegardes" | grep -v partiel | sort | tail -n 1)
dc run --rm -e RESTAURATION_CONFIRMEE=oui -v "$tmp/cle-privee.txt:/cle/medihome.key:ro" restauration restaurer.sh "/sauvegardes/$derniere"
dc up -d app
for _ in $(seq 1 30); do
    [ "$(curl -sk -o /dev/null -w '%{http_code}' https://localhost/up)" = "200" ] && break
    sleep 2
done
[ "$(curl -sk -o /dev/null -w '%{http_code}' https://localhost/up)" = "200" ] || echec "l'application ne redémarre pas après la restauration"
dc exec -T app cat /var/www/storage/app/private/essai.txt | grep -q "fichier d essai" || echec "fichier non restauré"
echo "Base et fichiers restaurés, application relancée."

echo
echo "Essai de la pile de production : réussi."
