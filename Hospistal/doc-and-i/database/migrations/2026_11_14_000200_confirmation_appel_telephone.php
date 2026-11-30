<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Consultation par téléphone : le patient confirme ou conteste l'appel
 * (une fois, dans le délai) ; une contestation est tranchée par la caisse
 * (maintenir les honoraires ou demander le remboursement), avec un motif.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('consultations', function (Blueprint $table) {
            $table->string('appel_confirmation', 10)->nullable();
            $table->timestamp('appel_confirmation_le')->nullable();
            $table->string('contestation_decision', 12)->nullable();
            $table->string('contestation_motif', 500)->nullable();
            $table->foreignUuid('contestation_traitee_par')->nullable()->constrained('users');
            $table->timestamp('contestation_traitee_le')->nullable();
        });
        DB::statement("ALTER TABLE consultations ADD CONSTRAINT consultations_appel_confirmation CHECK (
            (appel_confirmation IS NULL AND appel_confirmation_le IS NULL)
            OR (appel_confirmation IN ('confirme', 'conteste') AND appel_confirmation_le IS NOT NULL))");
        DB::statement("ALTER TABLE consultations ADD CONSTRAINT consultations_contestation CHECK (
            (contestation_decision IS NULL AND contestation_traitee_par IS NULL AND contestation_traitee_le IS NULL)
            OR (appel_confirmation = 'conteste' AND contestation_decision IN ('maintenir', 'rembourser')
                AND contestation_traitee_par IS NOT NULL AND contestation_traitee_le IS NOT NULL AND btrim(contestation_motif) <> ''))");
        DB::statement("CREATE INDEX consultations_contestations_ouvertes ON consultations (appel_confirmation_le) WHERE appel_confirmation = 'conteste' AND contestation_decision IS NULL");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS consultations_contestations_ouvertes');
        DB::statement('ALTER TABLE consultations DROP CONSTRAINT consultations_contestation');
        DB::statement('ALTER TABLE consultations DROP CONSTRAINT consultations_appel_confirmation');
        Schema::table('consultations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('contestation_traitee_par');
            $table->dropColumn(['appel_confirmation', 'appel_confirmation_le', 'contestation_decision', 'contestation_motif', 'contestation_traitee_le']);
        });
    }
};
