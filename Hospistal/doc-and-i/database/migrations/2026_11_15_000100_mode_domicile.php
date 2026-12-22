<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Mode « à domicile » : le médecin se déplace chez le patient.
 *
 * - zones_domicile : les 24 communes de Kinshasa, fermées et sans frais
 *   tant que le client n'a pas décidé (aucune valeur par défaut) ;
 *   l'administrateur fixe les frais de déplacement et ouvre une commune ;
 * - medecins.visites_domicile : le médecin se déplace (choix de
 *   l'administration, faux par défaut) ;
 * - rendez_vous : commune, adresse et repère du patient (chiffrés par
 *   l'application), frais de déplacement figés à la réservation (RG-13,
 *   déjà compris dans le prix). Une visite a les trois ; un autre mode n'en
 *   a aucun.
 */
return new class extends Migration
{
    private const COMMUNES = [
        'Bandalungwa', 'Barumbu', 'Bumbu', 'Gombe', 'Kalamu', 'Kasa-Vubu', 'Kimbanseke', 'Kinshasa',
        'Kintambo', 'Kisenso', 'Lemba', 'Limete', 'Lingwala', 'Makala', 'Maluku', 'Masina',
        'Matete', 'Mont-Ngafula', 'Ndjili', 'Ngaba', 'Ngaliema', 'Ngiri-Ngiri', 'Nsele', 'Selembao',
    ];

    public function up(): void
    {
        Schema::create('zones_domicile', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('commune', 40)->unique();
            $table->decimal('frais', 12, 2)->nullable();
            $table->char('devise', 3)->default('USD');
            $table->boolean('active')->default(false);
            $table->timestamps();
        });
        DB::statement("ALTER TABLE zones_domicile ADD CONSTRAINT zones_domicile_devise CHECK (devise IN ('USD', 'CDF'))");
        DB::statement('ALTER TABLE zones_domicile ADD CONSTRAINT zones_domicile_frais CHECK (frais IS NULL OR frais >= 0)');
        DB::statement('ALTER TABLE zones_domicile ADD CONSTRAINT zones_domicile_ouverte_avec_frais CHECK (NOT active OR frais IS NOT NULL)');

        $maintenant = now();
        DB::table('zones_domicile')->insert(array_map(fn (string $commune) => [
            'id' => (string) Str::uuid(), 'commune' => $commune, 'frais' => null, 'devise' => 'USD', 'active' => false,
            'created_at' => $maintenant, 'updated_at' => $maintenant,
        ], self::COMMUNES));

        Schema::table('medecins', function (Blueprint $table) {
            $table->boolean('visites_domicile')->default(false);
        });

        Schema::table('rendez_vous', function (Blueprint $table) {
            $table->string('domicile_commune', 40)->nullable();
            $table->text('domicile_adresse')->nullable();
            $table->text('domicile_repere')->nullable();
            $table->decimal('frais_deplacement', 12, 2)->nullable();
        });
        DB::statement('ALTER TABLE rendez_vous DROP CONSTRAINT rendez_vous_mode');
        DB::statement("ALTER TABLE rendez_vous ADD CONSTRAINT rendez_vous_mode CHECK (mode IN ('video', 'telephone', 'domicile'))");
        DB::statement("ALTER TABLE rendez_vous ADD CONSTRAINT rendez_vous_domicile CHECK (
            (mode = 'domicile' AND domicile_commune IS NOT NULL AND domicile_adresse IS NOT NULL
                AND frais_deplacement IS NOT NULL AND frais_deplacement >= 0 AND frais_deplacement <= prix)
            OR (mode <> 'domicile' AND domicile_commune IS NULL AND domicile_adresse IS NULL
                AND domicile_repere IS NULL AND frais_deplacement IS NULL))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE rendez_vous DROP CONSTRAINT rendez_vous_domicile');
        DB::statement('ALTER TABLE rendez_vous DROP CONSTRAINT rendez_vous_mode');
        DB::statement("ALTER TABLE rendez_vous ADD CONSTRAINT rendez_vous_mode CHECK (mode IN ('video', 'telephone'))");
        Schema::table('rendez_vous', fn (Blueprint $table) => $table->dropColumn(['domicile_commune', 'domicile_adresse', 'domicile_repere', 'frais_deplacement']));
        Schema::table('medecins', fn (Blueprint $table) => $table->dropColumn('visites_domicile'));
        Schema::dropIfExists('zones_domicile');
    }
};
