-- MediHome : rôles PostgreSQL de production (cahier des charges, section 6).
--
-- Trois rôles, chacun le strict nécessaire :
--   medihome_proprietaire  possède la base et les tables ; sert UNIQUEMENT
--                          aux migrations (php artisan migrate --database=pgsql_proprietaire).
--   medihome_application   rôle de l'application (app, worker, scheduler) :
--                          lit et écrit des lignes, rien d'autre. Il ne peut
--                          ni modifier la structure, ni désactiver les
--                          déclencheurs d'immuabilité (notes signées,
--                          ordonnances, certificats, journaux), réservés au
--                          propriétaire des tables.
--   medihome_sauvegarde    lecture seule, pour pg_dump (deploiement/sauvegarde).
--
-- À lancer par un superutilisateur, sur une base vide ou existante ; le
-- relancer ne casse rien (change seulement les mots de passe) :
--
--   psql -v ON_ERROR_STOP=1 -v base=medihome \
--        -v mdp_proprietaire="$MDP_PROPRIETAIRE" \
--        -v mdp_application="$MDP_APPLICATION" \
--        -v mdp_sauvegarde="$MDP_SAUVEGARDE" \
--        -f roles.sql
--
-- Base existante dont les tables appartiennent à un autre rôle (installation
-- antérieure) : d'abord, connecté à la base,
--   REASSIGN OWNED BY ancien_role TO medihome_proprietaire;

\set ON_ERROR_STOP on

-- 1. Rôles : créés s'ils n'existent pas, sans aucun pouvoir d'administration.
SELECT format('CREATE ROLE %I', r) FROM unnest(ARRAY['medihome_proprietaire', 'medihome_application', 'medihome_sauvegarde']) AS r
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = r) \gexec

SELECT format('ALTER ROLE %I LOGIN PASSWORD %L NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS INHERIT', r, p)
FROM (VALUES ('medihome_proprietaire', :'mdp_proprietaire'),
             ('medihome_application', :'mdp_application'),
             ('medihome_sauvegarde', :'mdp_sauvegarde')) AS v(r, p) \gexec

-- Aucun rôle ne doit pouvoir endosser le propriétaire (SET ROLE).
SELECT format('REVOKE %I FROM %I', 'medihome_proprietaire', m.rolname)
FROM pg_auth_members a JOIN pg_roles g ON g.oid = a.roleid JOIN pg_roles m ON m.oid = a.member
WHERE g.rolname = 'medihome_proprietaire' AND m.rolname IN ('medihome_application', 'medihome_sauvegarde') \gexec

-- 2. La base appartient au propriétaire ; personne d'autre ne s'y connecte.
SELECT format('ALTER DATABASE %I OWNER TO medihome_proprietaire', :'base') \gexec
SELECT format('REVOKE ALL ON DATABASE %I FROM PUBLIC', :'base') \gexec
SELECT format('GRANT CONNECT ON DATABASE %I TO medihome_application, medihome_sauvegarde', :'base') \gexec

\connect :base

-- 3. Schéma public : seul le propriétaire y crée des objets.
ALTER SCHEMA public OWNER TO medihome_proprietaire;
REVOKE ALL ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO medihome_application, medihome_sauvegarde;

-- 4. Droits sur les objets déjà créés (base existante)...
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO medihome_application;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO medihome_application;
GRANT SELECT ON ALL TABLES IN SCHEMA public TO medihome_sauvegarde;
GRANT SELECT ON ALL SEQUENCES IN SCHEMA public TO medihome_sauvegarde;

-- 5. ... et sur ceux que créeront les migrations à venir.
ALTER DEFAULT PRIVILEGES FOR ROLE medihome_proprietaire IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO medihome_application;
ALTER DEFAULT PRIVILEGES FOR ROLE medihome_proprietaire IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO medihome_application;
ALTER DEFAULT PRIVILEGES FOR ROLE medihome_proprietaire IN SCHEMA public
    GRANT SELECT ON TABLES TO medihome_sauvegarde;
ALTER DEFAULT PRIVILEGES FOR ROLE medihome_proprietaire IN SCHEMA public
    GRANT SELECT ON SEQUENCES TO medihome_sauvegarde;
