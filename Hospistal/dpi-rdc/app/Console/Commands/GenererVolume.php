<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Remplit la base avec un grand volume de données fictives (plusieurs années
 * d'activité) pour vérifier que les écrans restent fluides.
 *
 * Réservé aux bases de test : la commande refuse de tourner en production.
 * Tout se fait en SQL (generate_series) : quelques secondes pour des
 * centaines de milliers de lignes.
 */
class GenererVolume extends Command
{
    protected $signature = 'dpi:generer-volume
        {--patients=50000 : Nombre de patients à créer}
        {--visites=3 : Visites par patient (moyenne)}
        {--jours=1095 : Étalement dans le passé, en jours}
        {--force : Ne pas demander de confirmation}';

    protected $description = 'Génère un grand volume de données fictives pour les tests de charge (jamais en production)';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('Refusé : cette commande ne s\'exécute pas en production.');

            return self::FAILURE;
        }

        $nbPatients = max(1, (int) $this->option('patients'));
        $parPatient = max(1, (int) $this->option('visites'));
        $jours = max(1, (int) $this->option('jours'));
        $nbVisites = $nbPatients * $parPatient;

        if (! $this->option('force') && ! $this->confirm("Ajouter {$nbPatients} patients et {$nbVisites} visites fictives à la base « ".DB::connection()->getDatabaseName().' » ?')) {
            return self::SUCCESS;
        }

        $etab = DB::table('establishments')->value('id');
        $user = DB::table('users')->where('is_active', true)->value('id');
        $services = DB::table('services')->pluck('id')->all();
        $medicaments = DB::table('medicaments')->limit(50)->pluck('id')->all();
        if (! $etab || ! $user) {
            $this->error('Base vide : lancez d\'abord les seeders.');

            return self::FAILURE;
        }

        $lot = substr(md5((string) microtime(true)), 0, 6);
        $debut = microtime(true);
        $svc = $services ? "(ARRAY['".implode("','", $services)."']::uuid[])[1 + (g % ".count($services).')]' : 'NULL';

        DB::transaction(function () use ($nbPatients, $nbVisites, $parPatient, $jours, $etab, $user, $lot, $svc, $medicaments) {
            $this->line('Patients…');
            DB::statement("
                INSERT INTO patients (id, establishment_id, dossier_number, nom, prenom, postnom, sexe, date_naissance,
                    province, profession, created_at, updated_at)
                SELECT gen_random_uuid(), ?, 'V{$lot}-' || lpad(g::text, 7, '0'),
                    (ARRAY['KABASELE','MUKENDI','TSHIMANGA','ILUNGA','KALONJI','MBUYI','NGALULA','KASONGO','LUKUSA','MWAMBA','NSIMBA','LUBOYA','KABONGO','MAKIADI','BOKETSHU'])[1 + g % 15] || ' ' || (g % 997),
                    (ARRAY['Jean','Marie','Joseph','Grace','Patrick','Esther','Eric','Rose','Ange','Pauline','Didier','Chantal'])[1 + (g / 15) % 12],
                    (ARRAY['WA','BIN','KA','MU'])[1 + g % 4] || g,
                    CASE WHEN g % 2 = 0 THEN 'M' ELSE 'F' END,
                    DATE '1950-01-01' + (g * 7919 % 27000),
                    'Kinshasa', 'Commerçant',
                    now() - (g % ?) * interval '1 day', now()
                FROM generate_series(1, ?) g", [$etab, $jours, $nbPatients]);

            $this->line('Visites…');
            // Tables de travail : supprimées explicitement, car ON COMMIT ne
            // joue pas quand la commande tourne dans une transaction englobante.
            DB::statement('DROP TABLE IF EXISTS _vol_patients, _vol_visites');
            DB::statement("
                CREATE TEMP TABLE _vol_patients ON COMMIT DROP AS
                SELECT id, row_number() OVER () AS rn FROM patients WHERE dossier_number LIKE 'V{$lot}-%'");
            DB::statement("
                INSERT INTO visits (id, patient_id, establishment_id, user_id, type, statut, date_entree, date_sortie,
                    service_id, motif_consultation, created_at, updated_at)
                SELECT gen_random_uuid(), p.id, ?, ?,
                    (ARRAY['consultation_externe','consultation_externe','consultation_externe','urgence','hospitalisation'])[1 + g % 5],
                    'termine',
                    now() - (g % ?) * interval '1 day' - (g % 600) * interval '1 minute',
                    now() - (g % ?) * interval '1 day' + interval '3 hours',
                    {$svc}, 'Fièvre et céphalées',
                    now() - (g % ?) * interval '1 day', now()
                FROM generate_series(1, ?) g
                JOIN _vol_patients p ON p.rn = 1 + (g - 1) / ?", [$etab, $user, $jours, $jours, $jours, $nbVisites, $parPatient]);

            DB::statement("
                CREATE TEMP TABLE _vol_visites ON COMMIT DROP AS
                SELECT v.id, v.patient_id, v.date_entree, row_number() OVER () AS rn
                FROM visits v JOIN _vol_patients p ON p.id = v.patient_id");

            $this->line('Consultations…');
            DB::statement("
                INSERT INTO consultations (id, visit_id, user_id, date_consultation, type, statut, histoire_maladie,
                    diagnostics, conclusion, created_at, updated_at)
                SELECT gen_random_uuid(), id, ?, date_entree, 'initiale', 'valide', 'Fièvre depuis 3 jours',
                    '[{\"code\":\"1F40\",\"libelle\":\"Paludisme\"}]'::jsonb, 'Paludisme simple', date_entree, date_entree
                FROM _vol_visites", [$user]);

            $this->line('Factures, lignes et paiements…');
            DB::statement("
                INSERT INTO factures (id, patient_id, visit_id, establishment_id, numero_facture, date_facture, statut,
                    total_ht, total_ttc, patient_part, created_at, updated_at)
                SELECT gen_random_uuid(), patient_id, id, ?, 'FV{$lot}-' || lpad(rn::text, 8, '0'), date_entree,
                    CASE WHEN rn % 10 = 0 THEN 'emise' ELSE 'payee' END,
                    15000 + (rn % 7) * 2500, 15000 + (rn % 7) * 2500, 15000 + (rn % 7) * 2500, date_entree, date_entree
                FROM _vol_visites", [$etab]);
            DB::statement("
                INSERT INTO lignes_facture (id, facture_id, type, libelle, quantite, prix_unitaire, total_ligne, created_at)
                SELECT gen_random_uuid(), f.id, t.type, t.libelle, 1, f.total_ttc / 2, f.total_ttc / 2, f.date_facture
                FROM factures f
                CROSS JOIN (VALUES ('consultation', 'Consultation'), ('examen_labo', 'Goutte épaisse')) t(type, libelle)
                WHERE f.numero_facture LIKE 'FV{$lot}-%'");
            DB::statement("
                INSERT INTO paiements (id, facture_id, caissier_id, date_paiement, montant, montant_cdf, mode_paiement,
                    recu_numero, created_at)
                SELECT gen_random_uuid(), id, ?, date_facture, total_ttc, total_ttc,
                    CASE WHEN length(numero_facture) % 2 = 0 THEN 'especes' ELSE 'mobile_money' END,
                    'RV' || substr(numero_facture, 3), date_facture
                FROM factures WHERE numero_facture LIKE 'FV{$lot}-%' AND statut = 'payee'", [$user]);

            $this->line('Examens de laboratoire…');
            DB::statement("
                INSERT INTO examens_laboratoire (id, visit_id, patient_id, prescripteur_id, laborantin_id, date_prescription,
                    date_resultat, statut, domaine, numero_bon, conclusion, created_at, updated_at)
                SELECT gen_random_uuid(), id, patient_id, ?, ?, date_entree, date_entree + interval '2 hours',
                    'valide', CASE WHEN rn % 6 = 0 THEN 'imagerie' ELSE 'labo' END,
                    'BV{$lot}-' || lpad(rn::text, 8, '0'), 'RAS', date_entree, date_entree
                FROM _vol_visites WHERE rn % 2 = 0", [$user, $user]);

            $this->line('Ordonnances…');
            DB::statement("
                INSERT INTO prescriptions (id, consultation_id, patient_id, prescripteur_id, date_prescription, statut, created_at, updated_at)
                SELECT gen_random_uuid(), c.id, v.patient_id, ?, v.date_entree, 'dispensee', v.date_entree, v.date_entree
                FROM _vol_visites v JOIN consultations c ON c.visit_id = v.id WHERE v.rn % 3 = 0", [$user]);

            if ($medicaments) {
                $this->line('Mouvements de stock…');
                $meds = "(ARRAY['".implode("','", $medicaments)."']::uuid[])[1 + (g % ".count($medicaments).')]';
                DB::statement("
                    INSERT INTO mouvements_stock (id, medicament_id, establishment_id, user_id, type, quantite,
                        quantite_avant, quantite_apres, reference, created_at)
                    SELECT gen_random_uuid(), {$meds}, ?, ?, 'sortie_dispensation', 1 + g % 5, 1000, 995,
                        'VOL{$lot}', now() - (g % ?) * interval '1 day'
                    FROM generate_series(1, ?) g", [$etab, $user, $jours, $nbVisites]);
            }

            $this->line('Journal d\'audit…');
            DB::statement("
                INSERT INTO audit_logs (id, user_id, establishment_id, action, table_name, record_id, created_at)
                SELECT gen_random_uuid(), ?, ?, 'created', 'visits', id, date_entree FROM _vol_visites", [$user, $etab]);

            DB::statement('DROP TABLE IF EXISTS _vol_patients, _vol_visites');
        });

        DB::statement('ANALYZE');
        $this->info(sprintf('Terminé en %.1f s : %d patients, %d visites.', microtime(true) - $debut, $nbPatients, $nbVisites));

        return self::SUCCESS;
    }
}
