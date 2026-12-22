<?php

use App\Support\PlanComptable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * La comptabilité générale, et ce qui lui manquait pour être juste.
 *
 * Plan de comptes (référentiel SYSCOHADA), écritures en partie double,
 * immobilisations et leur amortissement, budget de recettes, engagements de
 * paiement signés par les patients. La date d'un remboursement d'acompte
 * n'était gardée nulle part : la trésorerie ne pouvait pas le situer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comptes_comptables', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('numero', 12)->unique();
            $table->string('libelle', 200);
            $table->boolean('est_actif')->default(true);
            $table->timestamps();
        });

        Schema::create('ecritures', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('numero', 60)->unique();
            $table->string('journal', 4); // VT, AV, TR, AC, OD, PA, AM, AN
            $table->date('date_ecriture');
            $table->string('libelle', 255);
            $table->string('piece', 100)->nullable();
            // automatique : tirée des pièces de l'application, recalculée
            // tant que le mois est ouvert. manuelle : saisie par le comptable.
            $table->boolean('est_automatique')->default(false);
            $table->string('statut', 12)->default('brouillon'); // brouillon, validee
            $table->foreignUuid('extourne_id')->nullable();
            $table->foreignUuid('saisie_par')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('validee_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validee_at')->nullable();
            $table->timestamps();
            $table->index(['date_ecriture', 'journal']);
            $table->index(['est_automatique', 'date_ecriture']);
        });

        Schema::create('lignes_ecriture', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('ecriture_id')->constrained('ecritures')->cascadeOnDelete();
            $table->string('compte', 12);
            // Le tiers : un assureur, un fournisseur, un agent.
            $table->string('tiers_type', 20)->nullable();
            $table->uuid('tiers_id')->nullable();
            $table->string('libelle', 255)->nullable();
            $table->decimal('debit', 18, 2)->default(0);
            $table->decimal('credit', 18, 2)->default(0);
            $table->unsignedSmallInteger('ordre')->default(0);
            $table->foreign('compte')->references('numero')->on('comptes_comptables')->cascadeOnUpdate();
            $table->index('ecriture_id');
            $table->index('compte');
            $table->index(['tiers_type', 'tiers_id']);
        });

        Schema::create('immobilisations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 40)->unique();
            $table->string('designation', 200);
            $table->string('categorie', 30);
            $table->date('date_acquisition');
            $table->decimal('valeur', 16, 2);
            $table->unsignedSmallInteger('duree_mois');
            $table->foreignUuid('depense_id')->nullable()->constrained('depenses')->nullOnDelete();
            $table->foreignUuid('equipement_id')->nullable()->constrained('equipements')->nullOnDelete();
            $table->foreignUuid('service_id')->nullable()->constrained('services')->nullOnDelete();
            $table->string('numero_serie', 100)->nullable();
            $table->date('date_sortie')->nullable();
            $table->string('motif_sortie', 200)->nullable();
            $table->text('observations')->nullable();
            $table->timestamps();
        });

        Schema::create('budgets_recettes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedSmallInteger('annee');
            $table->string('type', 40); // type d'acte facturé
            $table->decimal('montant_prevu_cdf', 16, 2)->default(0);
            $table->timestamps();
            $table->unique(['annee', 'type']);
        });

        // Reconnaissance de dette : le patient s'engage sur des échéances.
        Schema::create('engagements_paiement', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('numero', 40)->unique();
            $table->foreignUuid('patient_id')->constrained('patients');
            $table->date('date_engagement');
            $table->decimal('montant_cdf', 16, 2);
            // [{date, montant}] dans l'ordre des échéances.
            $table->jsonb('echeances');
            $table->string('garant_nom', 200)->nullable();
            $table->string('garant_telephone', 40)->nullable();
            $table->text('observations')->nullable();
            $table->string('statut', 12)->default('en_cours'); // en_cours, solde, annule
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['patient_id', 'statut']);
        });

        Schema::table('cautions', function (Blueprint $table) {
            $table->timestamp('rembourse_le')->nullable();
        });
        DB::table('cautions')->where('montant_rembourse', '>', 0)->update(['rembourse_le' => DB::raw('updated_at')]);

        Schema::table('fournisseurs', function (Blueprint $table) {
            $table->unsignedSmallInteger('delai_paiement_jours')->default(30);
        });

        // Le taux du jour de la réception : sans lui, une dette en dollars
        // changerait de valeur à chaque révision du change.
        Schema::table('receptions_stock', function (Blueprint $table) {
            $table->decimal('taux_change', 12, 4)->default(1);
        });
        $taux = DB::table('parametres')->where('cle', 'taux_change')->orderByDesc('updated_at')->value('valeur');
        $taux = array_merge(
            array_map(fn ($d) => (float) $d['taux_cdf'], config('dpi.devises', [])),
            array_map('floatval', (array) json_decode((string) $taux, true)),
        );
        foreach ($taux as $devise => $valeur) {
            if ($devise !== 'CDF' && $valeur > 0) {
                DB::table('receptions_stock')->where('devise', $devise)->update(['taux_change' => $valeur]);
            }
        }

        // Le compte de charge où tombe chaque rubrique de dépense.
        Schema::table('rubriques_depense', function (Blueprint $table) {
            $table->string('compte_comptable', 12)->nullable();
        });

        foreach (PlanComptable::COMPTES as $numero => $libelle) {
            DB::table('comptes_comptables')->insert([
                'id' => (string) Str::uuid(), 'numero' => (string) $numero, 'libelle' => $libelle,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach (PlanComptable::RUBRIQUES as $code => $compte) {
            DB::table('rubriques_depense')->where('code', $code)->update(['compte_comptable' => $compte]);
        }
        // Les rubriques ajoutées par l'établissement suivent leur nature.
        foreach (PlanComptable::NATURES as $nature => $compte) {
            DB::table('rubriques_depense')->whereNull('compte_comptable')->where('nature', $nature)->update(['compte_comptable' => $compte]);
        }

        // Production et créances se lisent par période et par payeur.
        Schema::table('facture_tiers_payant', function (Blueprint $t) {
            $t->index('ligne_facture_id', 'idx_ftp_ligne');
            $t->index('facture_id', 'idx_ftp_facture');
        });
        Schema::table('lignes_facture_convention', fn (Blueprint $t) => $t->index('facture_id', 'idx_lfc_facture'));
        Schema::table('lignes_avoir', fn (Blueprint $t) => $t->index('ligne_facture_id', 'idx_lignes_avoir_ligne'));
    }

    public function down(): void
    {
        Schema::table('lignes_avoir', fn (Blueprint $t) => $t->dropIndex('idx_lignes_avoir_ligne'));
        Schema::table('lignes_facture_convention', fn (Blueprint $t) => $t->dropIndex('idx_lfc_facture'));
        Schema::table('facture_tiers_payant', function (Blueprint $t) {
            $t->dropIndex('idx_ftp_facture');
            $t->dropIndex('idx_ftp_ligne');
        });
        Schema::table('rubriques_depense', fn (Blueprint $t) => $t->dropColumn('compte_comptable'));
        Schema::table('receptions_stock', fn (Blueprint $t) => $t->dropColumn('taux_change'));
        Schema::table('fournisseurs', fn (Blueprint $t) => $t->dropColumn('delai_paiement_jours'));
        Schema::table('cautions', fn (Blueprint $t) => $t->dropColumn('rembourse_le'));
        foreach (['engagements_paiement', 'budgets_recettes', 'immobilisations', 'lignes_ecriture', 'ecritures', 'comptes_comptables'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
