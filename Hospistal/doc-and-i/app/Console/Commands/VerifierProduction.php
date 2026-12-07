<?php

namespace App\Console\Commands;

use App\Services\Exploitation\ControleProduction;
use Illuminate\Console\Command;

/**
 * Contrôle de mise en production. Le conteneur de production le lance avant
 * php-fpm : un point bloquant empêche le service de démarrer (code de sortie 1).
 */
class VerifierProduction extends Command
{
    protected $signature = 'production:verifier';

    protected $description = 'Vérifie que la configuration est sûre pour la production (secrets, HTTPS, SMS, paiement, rôle de base, comptes de démonstration)';

    public function handle(ControleProduction $controle): int
    {
        $resultats = $controle->verifier();
        $symboles = [ControleProduction::OK => '<info>✔</info>', ControleProduction::AVERTISSEMENT => '<comment>!</comment>', ControleProduction::BLOQUANT => '<error>✘</error>'];

        foreach ($resultats as $r) {
            $this->line(sprintf('%s %s : %s', $symboles[$r['statut']], $r['titre'], $r['message']));
        }

        $bloquants = count(array_filter($resultats, fn ($r) => $r['statut'] === ControleProduction::BLOQUANT));
        $avertissements = count(array_filter($resultats, fn ($r) => $r['statut'] === ControleProduction::AVERTISSEMENT));
        $this->newLine();

        if ($bloquants > 0) {
            $this->error("Mise en production refusée : {$bloquants} point(s) bloquant(s) à corriger.");

            return self::FAILURE;
        }

        $this->info('Prêt pour la production'.($avertissements > 0 ? " ({$avertissements} avertissement(s) à traiter)." : '.'));

        return self::SUCCESS;
    }
}
