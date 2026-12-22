<?php

namespace App\Providers;

use App\Models\Avoir;
use App\Models\BonSortie;
use App\Models\Caution;
use App\Models\Consultation;
use App\Models\Facture;
use App\Models\FactureConvention;
use App\Models\FactureTiersPayant;
use App\Models\ImputationAcompte;
use App\Models\LigneAvoir;
use App\Models\LigneFacture;
use App\Models\LigneFactureConvention;
use App\Models\Paiement;
use App\Models\Patient;
use App\Models\ReglementConvention;
use App\Models\Visit;
use App\Observers\AuditObserver;
use App\Observers\JournalFinancierObserver;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // « Ce jour-là » sous forme d'intervalle : whereDate() enrobe la
        // colonne (date_entree::date) et empêche PostgreSQL d'utiliser son
        // index, ce qui parcourt toute la table à chaque appel.
        \Illuminate\Database\Query\Builder::macro('whereJour', function (string $colonne, mixed $jour) {
            try {
                $jour = \Illuminate\Support\Carbon::parse($jour);
            } catch (\Throwable) {
                // Date illisible (lien bricolé) : aucun résultat plutôt qu'une erreur.
                return $this->whereRaw('1 = 0');
            }

            /** @var \Illuminate\Database\Query\Builder $this */
            return $this->whereBetween($colonne, [$jour->copy()->startOfDay(), $jour->copy()->endOfDay()]);
        });

        // Les montants s'écrivent partout pareil : @fc(1250) → 1 250 FC.
        Blade::directive('fc', fn (string $e) => "<?php echo \\App\\Support\\Montant::fc({$e}); ?>");
        Blade::directive('nb', fn (string $e) => "<?php echo \\App\\Support\\Montant::ouTiret({$e}); ?>");

        // Le journal d'activité : chaque geste clinique garde son auteur.
        // C'est lui que lit la page « Activités » d'un utilisateur.
        foreach ([
            Patient::class, Visit::class, Consultation::class,
            \App\Models\Prescription::class, \App\Models\ExamenLaboratoire::class,
            \App\Models\Dispensation::class, \App\Models\SigneVital::class,
            \App\Models\DocumentClinique::class, \App\Models\AdministrationTraitement::class,
            \App\Models\Vaccination::class, \App\Models\RendezVous::class,
            \App\Models\NoteEvolution::class, \App\Models\ActeClinique::class,
            \App\Models\TransfertService::class,
            // Personnel, paie et livres : qui a changé quoi se retrouve aussi.
            \App\Models\Agent::class, \App\Models\CategorieAgent::class, \App\Models\BaremeCategorie::class,
            \App\Models\PeriodePaie::class, \App\Models\AvanceSalaire::class, \App\Models\AbsenceAgent::class,
            \App\Models\Ecriture::class, \App\Models\Immobilisation::class, \App\Models\EngagementPaiement::class,
        ] as $modele) {
            $modele::observe(AuditObserver::class);
        }

        // Les pièces de caisse ont leur propre journal, écrit sans délai.
        foreach ([
            Facture::class, LigneFacture::class, FactureTiersPayant::class,
            Paiement::class, Caution::class, ImputationAcompte::class,
            Avoir::class, LigneAvoir::class, BonSortie::class,
            FactureConvention::class, LigneFactureConvention::class,
            ReglementConvention::class,
        ] as $modele) {
            $modele::observe(JournalFinancierObserver::class);
        }
    }
}
