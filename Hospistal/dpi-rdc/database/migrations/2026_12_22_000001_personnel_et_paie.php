<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Le personnel et sa paie.
 *
 * L'hôpital payait ses agents sur un cahier : la dépense « salaires » arrivait
 * en caisse en un seul montant, sans dire qui, combien, ni pourquoi. Chaque
 * agent a désormais sa fiche (catégorie, contrat, service, mode de paiement),
 * chaque catégorie son barème, et chaque mois sa paie — préparée par l'un,
 * validée par l'autre, versée par la trésorerie.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories_agent', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 20)->unique();
            $table->string('libelle', 150);
            $table->unsignedSmallInteger('ordre')->default(0);
            $table->decimal('salaire_base', 16, 2)->default(0);
            $table->string('devise', 3)->default('CDF');
            $table->text('description')->nullable();
            $table->boolean('est_actif')->default(true);
            $table->timestamps();
        });

        // Ce qui s'ajoute au salaire de base ou s'en retire.
        Schema::create('rubriques_paie', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 20)->unique();
            $table->string('libelle', 150);
            $table->enum('sens', ['gain', 'retenue']);
            // fixe : un montant ; pourcentage : du salaire de base ;
            // unite : prix × quantité du mois (gardes, heures) ;
            // par_enfant : montant × enfants à charge.
            $table->enum('mode', ['fixe', 'pourcentage', 'unite', 'par_enfant'])->default('fixe');
            $table->boolean('imposable')->default(true);
            $table->boolean('cotisable')->default(true);
            // Une prime fixe suit-elle les jours réellement payés ?
            $table->boolean('proratisee')->default(true);
            // Une retenue versée à un tiers (mutuelle, syndicat) ; sinon
            // l'hôpital la garde (soins de l'agent).
            $table->boolean('a_reverser')->default(false);
            $table->unsignedSmallInteger('ordre')->default(0);
            $table->boolean('est_actif')->default(true);
            $table->timestamps();
        });

        // Barème : ce que touche toute une catégorie.
        Schema::create('baremes_categorie', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('categorie_agent_id')->constrained('categories_agent')->cascadeOnDelete();
            $table->foreignUuid('rubrique_paie_id')->constrained('rubriques_paie')->cascadeOnDelete();
            $table->decimal('valeur', 16, 2)->default(0);
            $table->string('devise', 3)->default('CDF');
            $table->timestamps();
            $table->unique(['categorie_agent_id', 'rubrique_paie_id']);
        });

        Schema::create('agents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('establishment_id')->nullable()->constrained('establishments')->nullOnDelete();
            $table->foreignUuid('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->string('matricule', 40)->unique();
            $table->string('nom', 100);
            $table->string('postnom', 100)->nullable();
            $table->string('prenom', 100);
            $table->string('sexe', 1)->nullable();
            $table->date('date_naissance')->nullable();
            $table->string('lieu_naissance', 150)->nullable();
            $table->string('etat_civil', 20)->nullable();
            $table->string('telephone', 40)->nullable();
            $table->string('email', 150)->nullable();
            $table->text('adresse')->nullable();
            $table->string('personne_a_prevenir', 200)->nullable();
            // Personnes à charge : pour l'impôt. Enfants : pour les allocations.
            $table->unsignedSmallInteger('personnes_a_charge')->default(0);
            $table->unsignedSmallInteger('enfants_a_charge')->default(0);

            $table->foreignUuid('categorie_agent_id')->nullable()->constrained('categories_agent')->nullOnDelete();
            $table->foreignUuid('service_id')->nullable()->constrained('services')->nullOnDelete();
            $table->string('fonction', 150)->nullable();
            $table->string('regime', 20)->default('contractuel'); // etat, contractuel, journalier, stagiaire
            $table->date('date_embauche')->nullable();
            $table->date('date_sortie')->nullable();
            $table->string('motif_sortie', 150)->nullable();
            $table->string('statut', 20)->default('actif'); // actif, suspendu, sorti

            $table->string('numero_cnss', 50)->nullable();
            $table->string('numero_ordre', 50)->nullable();
            // Un agent de l'État peut ne toucher de l'hôpital qu'une prime
            // locale : ses cotisations se règlent alors ailleurs.
            $table->boolean('soumis_cnss')->default(true);
            $table->boolean('soumis_ipr')->default(true);

            // Vide : le salaire de sa catégorie.
            $table->decimal('salaire_base', 16, 2)->nullable();
            $table->string('devise_salaire', 3)->default('CDF');
            $table->string('mode_paiement', 20)->default('especes'); // especes, virement, mobile_money
            $table->string('banque', 100)->nullable();
            $table->string('numero_compte', 100)->nullable();
            $table->string('numero_mobile_money', 40)->nullable();
            $table->text('observations')->nullable();
            $table->timestamps();
            $table->index(['statut', 'categorie_agent_id']);
            $table->index('service_id');
            $table->index(['nom', 'prenom']);
        });

        // Ce que touche — ou se voit retenir — un agent en particulier.
        Schema::create('elements_agent', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->foreignUuid('rubrique_paie_id')->constrained('rubriques_paie');
            $table->decimal('valeur', 16, 2);
            $table->string('devise', 3)->default('CDF');
            $table->date('du')->nullable();
            $table->date('au')->nullable();
            $table->string('motif', 200)->nullable();
            $table->timestamps();
            $table->index(['agent_id', 'rubrique_paie_id']);
        });

        // Gardes, heures supplémentaires, prime exceptionnelle : ce qui
        // change d'un mois à l'autre.
        Schema::create('variables_paie', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->string('mois', 7);
            $table->foreignUuid('rubrique_paie_id')->constrained('rubriques_paie');
            $table->decimal('quantite', 10, 2)->default(1);
            $table->decimal('valeur', 16, 2)->nullable(); // vide : le barème
            $table->string('devise', 3)->default('CDF');
            $table->string('motif', 200)->nullable();
            $table->foreignUuid('saisi_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['mois', 'agent_id']);
        });

        Schema::create('contrats_agent', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->string('type', 20); // cdi, cdd, journalier, stage, prestation, affectation
            $table->string('reference', 100)->nullable();
            $table->date('date_debut');
            $table->date('date_fin')->nullable();
            $table->date('fin_essai')->nullable();
            $table->string('document_path')->nullable();
            $table->text('observations')->nullable();
            $table->foreignUuid('saisi_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('date_fin');
        });

        Schema::create('absences_agent', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->string('type', 30);
            $table->date('du');
            $table->date('au');
            $table->unsignedSmallInteger('jours'); // jours ouvrables, du lundi au samedi
            $table->string('statut', 20)->default('demandee'); // demandee, approuvee, refusee
            $table->text('motif')->nullable();
            $table->text('reponse')->nullable();
            $table->foreignUuid('demande_par')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('decide_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decide_le')->nullable();
            $table->timestamps();
            $table->index(['agent_id', 'du', 'au']);
            $table->index(['statut', 'du']);
        });

        Schema::create('periodes_paie', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('mois', 7)->unique();
            $table->string('statut', 20)->default('brouillon'); // brouillon, validee, payee
            // Taux et barèmes figés : un bulletin de janvier ne change pas
            // parce que la CNSS a bougé en juin.
            $table->jsonb('parametres');
            $table->unsignedInteger('effectif')->default(0);
            $table->decimal('total_brut', 16, 2)->default(0);
            $table->decimal('total_retenues', 16, 2)->default(0);
            $table->decimal('total_net', 16, 2)->default(0);
            $table->decimal('total_charges_patronales', 16, 2)->default(0);
            $table->text('observations')->nullable();
            $table->foreignUuid('preparee_par')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('validee_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validee_at')->nullable();
            $table->timestamps();
        });

        Schema::create('bulletins_paie', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('numero', 40)->unique();
            $table->foreignUuid('periode_paie_id')->constrained('periodes_paie')->cascadeOnDelete();
            $table->foreignUuid('agent_id')->constrained('agents');
            // Situation de l'agent au moment de la paie, figée elle aussi.
            $table->foreignUuid('categorie_agent_id')->nullable()->constrained('categories_agent')->nullOnDelete();
            $table->string('categorie_libelle', 150)->nullable();
            $table->foreignUuid('service_id')->nullable()->constrained('services')->nullOnDelete();
            $table->string('fonction', 150)->nullable();
            $table->string('mode_paiement', 20)->default('especes');
            $table->string('coordonnees_paiement', 200)->nullable();
            $table->decimal('jours_ouvrables', 5, 1)->default(26);
            $table->decimal('jours_payes', 5, 1)->default(26);
            $table->decimal('salaire_base', 16, 2)->default(0);
            $table->decimal('brut', 16, 2)->default(0);
            $table->decimal('base_cnss', 16, 2)->default(0);
            $table->decimal('base_imposable', 16, 2)->default(0);
            $table->decimal('cnss_agent', 16, 2)->default(0);
            $table->decimal('ipr', 16, 2)->default(0);
            $table->decimal('avances', 16, 2)->default(0);
            $table->decimal('autres_retenues', 16, 2)->default(0);
            $table->decimal('net', 16, 2)->default(0);
            $table->decimal('cnss_patronale', 16, 2)->default(0);
            $table->decimal('inpp', 16, 2)->default(0);
            $table->decimal('onem', 16, 2)->default(0);
            $table->string('anomalie', 255)->nullable();
            $table->foreignUuid('depense_id')->nullable()->constrained('depenses')->nullOnDelete();
            $table->timestamp('paye_le')->nullable();
            $table->timestamps();
            $table->unique(['periode_paie_id', 'agent_id']);
            $table->index('agent_id');
            $table->index(['periode_paie_id', 'categorie_agent_id']);
        });

        Schema::create('lignes_bulletin', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('bulletin_paie_id')->constrained('bulletins_paie')->cascadeOnDelete();
            $table->foreignUuid('rubrique_paie_id')->nullable()->constrained('rubriques_paie')->nullOnDelete();
            $table->string('code', 20);
            $table->string('libelle', 200);
            $table->enum('sens', ['gain', 'retenue', 'patronale']);
            $table->decimal('base', 16, 2)->nullable();
            $table->decimal('taux', 10, 4)->nullable();
            $table->decimal('montant', 16, 2);
            $table->unsignedSmallInteger('ordre')->default(0);
            $table->index('bulletin_paie_id');
        });

        Schema::create('avances_salaire', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('numero', 40)->unique();
            $table->foreignUuid('agent_id')->constrained('agents');
            $table->date('date_demande');
            $table->decimal('montant', 16, 2); // en francs
            $table->unsignedSmallInteger('mensualites')->default(1);
            $table->string('premiere_retenue', 7); // mois AAAA-MM
            $table->decimal('rembourse', 16, 2)->default(0);
            $table->text('motif')->nullable();
            $table->string('statut', 20)->default('demandee'); // demandee, approuvee, versee, soldee, refusee
            $table->text('reponse')->nullable();
            $table->foreignUuid('depense_id')->nullable()->constrained('depenses')->nullOnDelete();
            $table->foreignUuid('demande_par')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('decide_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decide_le')->nullable();
            $table->timestamps();
            $table->index(['agent_id', 'statut']);
        });

        Schema::create('retenues_avance', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('avance_salaire_id')->constrained('avances_salaire')->cascadeOnDelete();
            $table->foreignUuid('bulletin_paie_id')->constrained('bulletins_paie')->cascadeOnDelete();
            $table->decimal('montant', 16, 2);
            $table->timestamps();
        });

        // D'où vient une dépense : une paie, des charges sociales, une avance.
        Schema::table('depenses', function (Blueprint $table) {
            $table->string('origine', 20)->nullable();
            $table->foreignUuid('periode_paie_id')->nullable()->constrained('periodes_paie')->nullOnDelete();
            $table->foreignUuid('categorie_agent_id')->nullable()->constrained('categories_agent')->nullOnDelete();
            $table->text('motif_depassement')->nullable();
        });

        $this->semer();
    }

    private function semer(): void
    {
        // Les catégories usuelles d'un hôpital ; leurs salaires sont à zéro,
        // c'est à l'établissement de les fixer.
        $categories = [
            ['MED-SPE', 'Médecins spécialistes'], ['MED-GEN', 'Médecins généralistes'], ['PHA', 'Pharmaciens'],
            ['INF-A0', 'Infirmiers licenciés (A0)'], ['INF-A1', 'Infirmiers gradués (A1)'],
            ['INF-A2', 'Infirmiers diplômés (A2)'], ['INF-A3', 'Infirmiers auxiliaires (A3)'],
            ['SAGE', 'Sages-femmes et accoucheuses'], ['LAB', 'Techniciens de laboratoire'],
            ['IMG', 'Techniciens d\'imagerie'], ['ADM', 'Personnel administratif et financier'],
            ['TEC', 'Personnel technique et chauffeurs'], ['HYG', 'Hygiène, entretien et cuisine'], ['SEC', 'Gardiennage et sécurité'],
        ];
        foreach ($categories as $i => [$code, $libelle]) {
            DB::table('categories_agent')->insert([
                'id' => (string) Str::uuid(), 'code' => $code, 'libelle' => $libelle, 'ordre' => $i + 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // code, libellé, sens, mode, imposable, cotisable, proratisée
        $rubriques = [
            ['PRISQ', 'Prime de risque', 'gain', 'pourcentage', true, true, true],
            ['PFONC', 'Prime de fonction', 'gain', 'fixe', true, true, true],
            ['PTECH', 'Prime de technicité', 'gain', 'fixe', true, true, true],
            ['GARDE', 'Gardes', 'gain', 'unite', true, true, false],
            ['HSUP', 'Heures supplémentaires', 'gain', 'unite', true, true, false],
            ['PRIME', 'Prime exceptionnelle', 'gain', 'fixe', true, true, false],
            ['LOGT', 'Indemnité de logement', 'gain', 'fixe', false, false, true],
            ['TRANS', 'Indemnité de transport', 'gain', 'fixe', false, false, true],
            ['ALLOC', 'Allocations familiales', 'gain', 'par_enfant', false, false, false],
            ['MUTU', 'Mutuelle du personnel', 'retenue', 'fixe', false, false, false],
            ['SYND', 'Cotisation syndicale', 'retenue', 'fixe', false, false, false],
            ['SOINS', 'Soins à charge de l\'agent', 'retenue', 'fixe', false, false, false],
            ['DIVR', 'Retenue diverse', 'retenue', 'fixe', false, false, false],
        ];
        foreach ($rubriques as $i => [$code, $libelle, $sens, $mode, $imposable, $cotisable, $prorata]) {
            DB::table('rubriques_paie')->insert([
                'id' => (string) Str::uuid(), 'code' => $code, 'libelle' => $libelle, 'sens' => $sens, 'mode' => $mode,
                'imposable' => $imposable, 'cotisable' => $cotisable, 'proratisee' => $prorata, 'a_reverser' => in_array($code, ['MUTU', 'SYND'], true), 'ordre' => $i + 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        if (! DB::table('rubriques_depense')->where('code', 'CHS')->exists()) {
            DB::table('rubriques_depense')->insert([
                'id' => (string) Str::uuid(), 'code' => 'CHS', 'libelle' => 'Cotisations et impôts sur salaires',
                'nature' => 'personnel', 'est_actif' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('depenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('periode_paie_id');
            $table->dropConstrainedForeignId('categorie_agent_id');
            $table->dropColumn(['origine', 'motif_depassement']);
        });
        foreach (['retenues_avance', 'avances_salaire', 'lignes_bulletin', 'bulletins_paie', 'periodes_paie',
            'absences_agent', 'contrats_agent', 'variables_paie', 'elements_agent', 'agents',
            'baremes_categorie', 'rubriques_paie', 'categories_agent'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
