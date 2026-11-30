<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mode de consultation choisi par le patient à la réservation : appel vidéo
 * (par défaut, comme jusqu'ici) ou téléphone (le médecin appelle le patient
 * sur son numéro vérifié). Les autres modes (présentiel, domicile)
 * attendent les décisions du client (lieux, zones, frais).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rendez_vous', function (Blueprint $table) {
            $table->string('mode', 20)->default('video');
        });
        DB::statement("ALTER TABLE rendez_vous ADD CONSTRAINT rendez_vous_mode CHECK (mode IN ('video', 'telephone'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE rendez_vous DROP CONSTRAINT rendez_vous_mode');
        Schema::table('rendez_vous', fn (Blueprint $table) => $table->dropColumn('mode'));
    }
};
