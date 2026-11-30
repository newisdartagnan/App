<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Certificats médicaux et résumé de fin de consultation (demande MediHome,
 * sur le modèle de l'ordonnance PRE-01/PRE-03 et de RG-11).
 *
 * - certificats_medicaux : attestation de consultation, repos médical,
 *   aptitude. Numérotés CM-AAAA-NNNNNN sans trou, identités figées et
 *   scellées (HMAC), code de vérification du QR code, clé d'idempotence.
 *   Non modifiables (déclencheur) : une erreur se corrige par un nouveau.
 * - resumes_consultation : ce que le patient doit retenir (synthèse,
 *   conseils, signes d'alerte, contrôle). Scellé, non modifiable ; une
 *   correction est un nouveau résumé.
 * - acces_dossier : lectures des certificats et résumés par le médecin.
 */
return new class extends Migration
{
    private const OBJETS_AVANT = ['dossier', 'dossier_appel', 'piece_jointe_appel', 'note', 'ordonnances', 'ordonnance_pdf', 'alertes_prescription', 'resultats_examen', 'resultat_pdf'];

    private const OBJETS_CERTIFICATS = ['certificats', 'certificat_pdf', 'resumes'];

    public function up(): void
    {
        Schema::create('certificats_medicaux', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('numero', 30)->unique();
            $table->string('type', 20);
            $table->foreignUuid('rendez_vous_id')->constrained('rendez_vous');
            $table->foreignUuid('medecin_id')->constrained('medecins');
            $table->foreignUuid('patient_id')->constrained('users');
            // Jour de la consultation (Kinshasa), figé : aucune date du certificat ne le précède.
            $table->date('consultation_le');
            $table->date('date_debut')->nullable();
            $table->date('date_fin')->nullable();
            $table->string('objet', 200)->nullable();
            $table->string('conclusion', 30)->nullable();
            $table->text('observations')->nullable();
            $table->string('patient_nom', 255);
            $table->date('patient_naissance')->nullable();
            $table->string('medecin_nom', 255);
            $table->string('medecin_numero_ordre', 50);
            $table->timestamp('signee_le');
            $table->char('empreinte', 64);
            $table->unsignedSmallInteger('signature_version')->default(1);
            $table->string('code_verification', 32)->unique();
            $table->uuid('cle_idempotence')->unique();
            $table->timestamps();

            $table->index(['patient_id', 'signee_le']);
        });
        DB::statement("ALTER TABLE certificats_medicaux ADD CONSTRAINT certificats_type CHECK (type IN ('consultation', 'repos', 'aptitude'))");
        DB::statement(<<<'SQL'
            ALTER TABLE certificats_medicaux ADD CONSTRAINT certificats_champs_du_type CHECK (
                (type = 'consultation' AND date_debut IS NULL AND date_fin IS NULL AND objet IS NULL AND conclusion IS NULL)
                OR (type = 'repos' AND date_debut IS NOT NULL AND date_fin IS NOT NULL AND date_debut >= consultation_le
                    AND date_fin >= date_debut AND objet IS NULL AND conclusion IS NULL)
                OR (type = 'aptitude' AND date_debut IS NULL AND date_fin IS NULL AND btrim(objet) <> ''
                    AND conclusion IN ('apte', 'apte_avec_restrictions', 'inapte'))
            )
        SQL);

        Schema::create('resumes_consultation', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('rendez_vous_id')->constrained('rendez_vous');
            $table->foreignUuid('medecin_id')->constrained('medecins');
            $table->foreignUuid('patient_id')->constrained('users');
            $table->text('synthese');
            $table->text('conseils')->nullable();
            $table->text('signes_alerte')->nullable();
            $table->string('controle', 200)->nullable();
            $table->string('medecin_nom', 255);
            $table->timestamp('signe_le');
            $table->char('empreinte', 64);
            $table->unsignedSmallInteger('signature_version')->default(1);
            $table->uuid('cle_idempotence')->unique();
            $table->timestamps();

            $table->index(['rendez_vous_id', 'signe_le']);
        });
        DB::statement("ALTER TABLE resumes_consultation ADD CONSTRAINT resumes_synthese CHECK (btrim(synthese) <> '')");

        foreach (['certificats_medicaux', 'resumes_consultation'] as $table) {
            DB::unprepared(<<<SQL
                CREATE TRIGGER {$table}_non_modifiables BEFORE UPDATE OR DELETE ON {$table}
                    FOR EACH ROW EXECUTE FUNCTION refuser_modification_dossier();
                CREATE TRIGGER {$table}_sans_truncate BEFORE TRUNCATE ON {$table}
                    FOR EACH STATEMENT EXECUTE FUNCTION refuser_modification_dossier();
            SQL);
        }

        DB::statement('ALTER TABLE acces_dossier DROP CONSTRAINT acces_dossier_objet');
        DB::statement("ALTER TABLE acces_dossier ADD CONSTRAINT acces_dossier_objet CHECK (objet IN ('".implode("', '", [...self::OBJETS_AVANT, ...self::OBJETS_CERTIFICATS])."'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE acces_dossier DROP CONSTRAINT acces_dossier_objet');
        DB::statement("ALTER TABLE acces_dossier ADD CONSTRAINT acces_dossier_objet CHECK (objet IN ('".implode("', '", self::OBJETS_AVANT)."'))");
        Schema::dropIfExists('resumes_consultation');
        Schema::dropIfExists('certificats_medicaux');
    }
};
