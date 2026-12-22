<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Consultation du jour, non programmée (demande à la volée) : le patient qui
 * doit consulter aujourd'hui (certificat pour un voyage, un visa…) demande
 * une consultation en vidéo ou au téléphone, à commencer au plus tard à une
 * heure donnée ; le premier médecin qui accepte fixe l'heure, hors de ses
 * plages, puis le patient paie comme pour un rendez-vous.
 *
 * - demandes_du_jour : en_attente → acceptee (médecin, rendez-vous, heure
 *   d'acceptation, ensemble) | expiree (personne à temps) | annulee (par le
 *   patient). Une seule demande en attente par patient, garantie en base ;
 * - medecins.garde_jusqu_a : le médecin est « de garde » jusqu'à cette heure
 *   et reçoit un SMS à chaque nouvelle demande de sa spécialité ;
 * - rendez_vous.demande_du_jour_id : le rendez-vous né d'une acceptation ;
 * - demandes_consultation.statut gagne « en_attente_medecin » : la demande
 *   attend un médecin du jour et ne se réserve pas en même temps.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demandes_du_jour', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('demande_id')->constrained('demandes_consultation');
            $table->foreignUuid('patient_id')->constrained('users');
            $table->foreignUuid('type_consultation_id')->constrained('types_consultation');
            $table->foreignUuid('specialite_id')->constrained('specialites');
            $table->string('mode', 20);
            // Heure de début la plus tardive acceptée par le patient (heure de Kinshasa).
            $table->timestamp('au_plus_tard');
            $table->string('statut', 20)->default('en_attente');
            $table->foreignUuid('medecin_id')->nullable()->constrained('medecins');
            $table->foreignUuid('rendez_vous_id')->nullable()->constrained('rendez_vous');
            $table->timestamp('accepte_le')->nullable();
            // Expiration ou annulation.
            $table->timestamp('close_le')->nullable();
            // Médecins de garde prévenus par SMS.
            $table->unsignedSmallInteger('medecins_alertes')->default(0);
            $table->timestamps();

            $table->index(['specialite_id', 'statut', 'au_plus_tard']);
            $table->index(['patient_id', 'created_at']);
            $table->index(['statut', 'au_plus_tard']);
        });
        DB::statement("ALTER TABLE demandes_du_jour ADD CONSTRAINT demandes_du_jour_mode CHECK (mode IN ('video', 'telephone'))");
        DB::statement("ALTER TABLE demandes_du_jour ADD CONSTRAINT demandes_du_jour_statut CHECK (statut IN ('en_attente', 'acceptee', 'expiree', 'annulee'))");
        DB::statement("ALTER TABLE demandes_du_jour ADD CONSTRAINT demandes_du_jour_acceptee CHECK (
            (statut = 'acceptee') = (medecin_id IS NOT NULL AND rendez_vous_id IS NOT NULL AND accepte_le IS NOT NULL))");
        DB::statement("ALTER TABLE demandes_du_jour ADD CONSTRAINT demandes_du_jour_close CHECK (
            (statut IN ('expiree', 'annulee')) = (close_le IS NOT NULL))");
        // Un patient n'attend qu'une consultation du jour à la fois.
        DB::statement("CREATE UNIQUE INDEX demandes_du_jour_une_en_attente_par_patient ON demandes_du_jour (patient_id) WHERE statut = 'en_attente'");

        Schema::table('medecins', function (Blueprint $table) {
            $table->timestamp('garde_jusqu_a')->nullable();
        });

        Schema::table('rendez_vous', function (Blueprint $table) {
            $table->foreignUuid('demande_du_jour_id')->nullable()->unique()->constrained('demandes_du_jour');
        });

        DB::statement('ALTER TABLE demandes_consultation DROP CONSTRAINT demandes_statut');
        DB::statement("ALTER TABLE demandes_consultation ADD CONSTRAINT demandes_statut CHECK (statut IN ('ouverte', 'reservee', 'orientee_urgence', 'annulee', 'en_attente_medecin'))");
    }

    public function down(): void
    {
        DB::table('demandes_consultation')->where('statut', 'en_attente_medecin')->update(['statut' => 'ouverte']);
        DB::statement('ALTER TABLE demandes_consultation DROP CONSTRAINT demandes_statut');
        DB::statement("ALTER TABLE demandes_consultation ADD CONSTRAINT demandes_statut CHECK (statut IN ('ouverte', 'reservee', 'orientee_urgence', 'annulee'))");

        Schema::table('rendez_vous', function (Blueprint $table) {
            $table->dropConstrainedForeignId('demande_du_jour_id');
        });
        Schema::table('medecins', fn (Blueprint $table) => $table->dropColumn('garde_jusqu_a'));
        Schema::dropIfExists('demandes_du_jour');
    }
};
