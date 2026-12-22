<?php

namespace App\Console\Commands;

use App\Services\RendezVous\ConsultationDuJourService;
use Illuminate\Console\Command;

/** Consultation du jour : expire les demandes qu'aucun médecin ne peut plus accepter à temps (planifiée chaque minute). */
class ExpirerDemandesDuJour extends Command
{
    protected $signature = 'rdv:expirer-demandes-du-jour';

    protected $description = 'Passe en « expirée » les demandes de consultation du jour que plus aucun médecin ne peut accepter avant l\'heure limite du patient, et prévient le patient par SMS.';

    public function handle(ConsultationDuJourService $service): int
    {
        $this->info($service->expirerEchues().' demande(s) du jour expirée(s).');

        return self::SUCCESS;
    }
}
