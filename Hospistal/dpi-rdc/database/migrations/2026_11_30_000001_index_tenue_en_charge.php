<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Index des clés étrangères et des colonnes de tri les plus lues.
 *
 * PostgreSQL n'indexe pas les clés étrangères de lui-même : sans ces index,
 * lire les lignes d'une facture, les paiements d'un patient ou les examens
 * d'une visite parcourt toute la table, et les écrans ralentissent à mesure
 * que l'hôpital accumule des années de données.
 */
return new class extends Migration
{
    private const INDEX = [
        'idx_lignes_facture_facture' => 'lignes_facture (facture_id)',
        'idx_paiements_facture' => 'paiements (facture_id)',
        'idx_paiements_date' => 'paiements (date_paiement)',
        'idx_factures_patient' => 'factures (patient_id, date_facture)',
        'idx_factures_visit' => 'factures (visit_id)',
        'idx_factures_statut_date' => 'factures (statut, date_facture)',
        'idx_factures_prescription' => 'factures (prescription_id)',
        'idx_prescriptions_patient' => 'prescriptions (patient_id, date_prescription)',
        'idx_prescriptions_consultation' => 'prescriptions (consultation_id)',
        'idx_prescriptions_statut_date' => 'prescriptions (statut, date_prescription)',
        'idx_lignes_prescription_prescription' => 'lignes_prescription (prescription_id)',
        'idx_examens_visit' => 'examens_laboratoire (visit_id)',
        'idx_examens_facture' => 'examens_laboratoire (facture_id)',
        'idx_examens_statut_date' => 'examens_laboratoire (domaine, statut, date_prescription)',
        'idx_visits_statut_date' => 'visits (statut, date_entree)',
        'idx_visits_lit' => 'visits (lit_id)',
        'idx_visits_service_statut' => 'visits (service_id, statut)',
        'idx_patients_created' => 'patients (created_at)',
        'idx_mouvements_medicament' => 'mouvements_stock (medicament_id, created_at)',
        'idx_audit_logs_created' => 'audit_logs (created_at)',
        'idx_audit_logs_user' => 'audit_logs (user_id, created_at)',
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::INDEX as $nom => $definition) {
            $table = strtok($definition, ' ');
            if (DB::selectOne('select to_regclass(?) as t', [$table])->t === null) {
                continue;
            }
            DB::statement("CREATE INDEX IF NOT EXISTS {$nom} ON {$definition}");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (array_keys(self::INDEX) as $nom) {
            DB::statement("DROP INDEX IF EXISTS {$nom}");
        }
    }
};
