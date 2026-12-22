<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Appel vidéo : signal « etat » (micro, caméra, réception de l'image et du son
 * de l'autre), pour que le médecin sache que le patient le voit et l'entend.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE signaux_consultation DROP CONSTRAINT signaux_type');
        DB::statement("ALTER TABLE signaux_consultation ADD CONSTRAINT signaux_type CHECK (type IN ('offre', 'reponse', 'candidat', 'raccroche', 'audio_seul', 'pret', 'etat'))");
    }

    public function down(): void
    {
        DB::table('signaux_consultation')->where('type', 'etat')->delete();
        DB::statement('ALTER TABLE signaux_consultation DROP CONSTRAINT signaux_type');
        DB::statement("ALTER TABLE signaux_consultation ADD CONSTRAINT signaux_type CHECK (type IN ('offre', 'reponse', 'candidat', 'raccroche', 'audio_seul', 'pret'))");
    }
};
