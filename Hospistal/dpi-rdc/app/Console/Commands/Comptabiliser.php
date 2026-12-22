<?php

namespace App\Console\Commands;

use App\Services\ComptabiliteService;
use Illuminate\Console\Command;

/** Met les livres à jour, chaque nuit, à partir des pièces de l'application. */
class Comptabiliser extends Command
{
    protected $signature = 'dpi:comptabiliser';

    protected $description = 'Recalcule les écritures comptables automatiques des mois ouverts';

    public function handle(ComptabiliteService $comptabilite): int
    {
        $debut = microtime(true);
        $bilan = $comptabilite->comptabiliser();
        $this->info(sprintf('%d écriture(s), %d ligne(s), en %.1f s.', $bilan['ecritures'], $bilan['lignes'], microtime(true) - $debut));

        return self::SUCCESS;
    }
}
