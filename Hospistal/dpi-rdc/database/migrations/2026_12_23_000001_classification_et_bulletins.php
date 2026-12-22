<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * La classification professionnelle (M1, M2, M3…) et le bulletin détaillé.
 *
 * La catégorie dit le métier, la classification dit le niveau : deux
 * infirmiers A1 ne gagnent pas la même chose si l'un est M1 et l'autre M3.
 * Le bulletin, lui, se paie en francs ou en dollars, arrondi au billet, et
 * garde la trace de son envoi par courriel.
 */
return new class extends Migration
{
    private const MODES = ['fixe', 'pourcentage', 'unite', 'par_enfant'];

    private const NOUVELLES = [
        ['COMPL', 'Complément de salaire', 'gain', 'par_jour', true, true, true, false],
        ['ANNU', 'Annuité', 'gain', 'par_annee', true, true, true, false],
        ['CSOLI', 'Caisse de solidarité', 'retenue', 'fixe', false, false, false, true],
        ['CSOCI', 'Caisse sociale', 'retenue', 'fixe', false, false, false, true],
    ];

    public function up(): void
    {
        Schema::create('grades_agent', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 20)->unique();
            $table->string('libelle', 150);
            $table->string('groupe', 80)->nullable();
            $table->unsignedSmallInteger('ordre')->default(0);
            // Zéro : le salaire reste celui de la catégorie.
            $table->decimal('salaire_base', 16, 2)->default(0);
            $table->string('devise', 3)->default('CDF');
            // Les grilles se négocient souvent à la journée.
            $table->boolean('par_jour')->default(false);
            $table->boolean('est_actif')->default(true);
            $table->timestamps();
        });

        Schema::create('baremes_grade', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('grade_agent_id')->constrained('grades_agent')->cascadeOnDelete();
            $table->foreignUuid('rubrique_paie_id')->constrained('rubriques_paie')->cascadeOnDelete();
            $table->decimal('valeur', 16, 2)->default(0);
            $table->string('devise', 3)->default('CDF');
            $table->timestamps();
            $table->unique(['grade_agent_id', 'rubrique_paie_id']);
        });

        Schema::table('agents', function (Blueprint $table) {
            $table->foreignUuid('grade_agent_id')->nullable()->constrained('grades_agent')->nullOnDelete();
            // Vide : la monnaie de paie de l'hôpital.
            $table->string('devise_paie', 3)->nullable();
            $table->index('grade_agent_id');
        });

        Schema::table('bulletins_paie', function (Blueprint $table) {
            $table->foreignUuid('grade_agent_id')->nullable()->constrained('grades_agent')->nullOnDelete();
            $table->string('grade_libelle', 180)->nullable();
            // Les montants restent en francs, monnaie des livres ; la devise
            // et le taux figé disent comment le bulletin s'écrit et se paie.
            $table->string('devise', 3)->default('CDF');
            $table->decimal('taux_change', 16, 4)->default(1);
            $table->decimal('net_devise', 16, 2)->default(0);
            $table->decimal('arrondi', 16, 2)->default(0);
            $table->string('envoi_statut', 20)->nullable(); // en_attente, envoye, echec
            $table->string('envoi_adresse', 150)->nullable();
            $table->timestamp('envoi_le')->nullable();
            $table->string('envoi_erreur', 255)->nullable();
            $table->foreignUuid('envoi_par')->nullable()->constrained('users')->nullOnDelete();
        });
        DB::table('bulletins_paie')->update(['net_devise' => DB::raw('net')]);

        // La quinzaine est une avance reprise en fin de mois, sous son nom.
        Schema::table('avances_salaire', function (Blueprint $table) {
            $table->string('type', 20)->default('avance');
        });

        $this->modes([...self::MODES, 'par_jour', 'par_annee']);
        $this->semer();
    }

    private function modes(array $modes): void
    {
        DB::statement('ALTER TABLE rubriques_paie DROP CONSTRAINT IF EXISTS rubriques_paie_mode_check');
        DB::statement("ALTER TABLE rubriques_paie ADD CONSTRAINT rubriques_paie_mode_check CHECK (mode IN ('".implode("', '", $modes)."'))");
    }

    private function semer(): void
    {
        // Le complément et l'annuité se lisent juste après le salaire.
        DB::table('rubriques_paie')->increment('ordre', 2);
        $ordre = ['gain' => 0, 'retenue' => (int) DB::table('rubriques_paie')->max('ordre')];
        foreach (self::NOUVELLES as [$code, $libelle, $sens, $mode, $imposable, $cotisable, $prorata, $reverser]) {
            DB::table('rubriques_paie')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'code' => $code, 'libelle' => $libelle, 'sens' => $sens, 'mode' => $mode,
                'imposable' => $imposable, 'cotisable' => $cotisable, 'proratisee' => $prorata, 'a_reverser' => $reverser,
                'ordre' => ++$ordre[$sens], 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        foreach ([1, 2, 3] as $n) {
            DB::table('grades_agent')->insert([
                'id' => (string) Str::uuid(), 'code' => "M{$n}", 'libelle' => "Maîtrise {$n}", 'groupe' => 'Agents de maîtrise', 'ordre' => $n,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Une rubrique ajoutée ici disparaît si rien ne s'en sert ; une ligne
        // de bulletin déjà écrite, elle, garde la sienne.
        DB::table('rubriques_paie')->whereIn('code', array_column(self::NOUVELLES, 0))
            ->whereNotExists(fn ($q) => $q->from('lignes_bulletin')->whereColumn('rubrique_paie_id', 'rubriques_paie.id'))
            ->whereNotExists(fn ($q) => $q->from('variables_paie')->whereColumn('rubrique_paie_id', 'rubriques_paie.id'))
            ->whereNotExists(fn ($q) => $q->from('elements_agent')->whereColumn('rubrique_paie_id', 'rubriques_paie.id'))
            ->whereNotExists(fn ($q) => $q->from('baremes_categorie')->whereColumn('rubrique_paie_id', 'rubriques_paie.id'))
            ->delete();
        DB::table('rubriques_paie')->where('mode', 'par_annee')->update(['mode' => 'pourcentage']);
        DB::table('rubriques_paie')->where('mode', 'par_jour')->update(['mode' => 'fixe']);
        $this->modes(self::MODES);

        Schema::table('avances_salaire', fn (Blueprint $table) => $table->dropColumn('type'));
        Schema::table('bulletins_paie', function (Blueprint $table) {
            $table->dropConstrainedForeignId('grade_agent_id');
            $table->dropConstrainedForeignId('envoi_par');
            $table->dropColumn(['grade_libelle', 'devise', 'taux_change', 'net_devise', 'arrondi', 'envoi_statut', 'envoi_adresse', 'envoi_le', 'envoi_erreur']);
        });
        Schema::table('agents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('grade_agent_id');
            $table->dropColumn('devise_paie');
        });
        Schema::dropIfExists('baremes_grade');
        Schema::dropIfExists('grades_agent');
    }
};
