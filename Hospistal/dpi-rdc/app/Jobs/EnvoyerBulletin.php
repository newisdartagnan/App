<?php

namespace App\Jobs;

use App\Mail\BulletinPaieMail;
use App\Models\BulletinPaie;
use App\Services\EnvoiBulletinService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use Laravel\Telescope\Telescope;

/**
 * Envoie un bulletin. La connexion tombe souvent : on réessaie pendant
 * plusieurs heures avant de déclarer l'échec.
 */
class EnvoyerBulletin implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 55;

    public function __construct(public string $bulletinId) {}

    /** @return array<int, int> secondes entre deux essais */
    public function backoff(): array
    {
        return [60, 600, 3600, 10800];
    }

    public function handle(EnvoiBulletinService $envois): void
    {
        $bulletin = BulletinPaie::with(['agent', 'periode'])->find($this->bulletinId);
        // Recalculée ou rouverte entre-temps : ce bulletin ne vaut plus rien.
        if (! $bulletin || $bulletin->envoi_statut !== 'en_attente') {
            return;
        }
        if ($bulletin->periode->estModifiable()) {
            $bulletin->update(['envoi_statut' => null, 'envoi_adresse' => null]);

            return;
        }

        // Telescope garde une copie des courriels, pièces jointes comprises :
        // un salaire n'a rien à y faire.
        Telescope::withoutRecording(fn () => Mail::to($bulletin->envoi_adresse)
            ->send(new BulletinPaieMail($bulletin, $envois->pdf($bulletin), $envois->nomFichier($bulletin))));
        $bulletin->update(['envoi_statut' => 'envoye', 'envoi_le' => now(), 'envoi_erreur' => null]);
    }

    public function failed(?\Throwable $e): void
    {
        BulletinPaie::whereKey($this->bulletinId)->where('envoi_statut', 'en_attente')->update([
            'envoi_statut' => 'echec', 'envoi_erreur' => $e ? EnvoiBulletinService::erreurLisible($e) : 'Envoi interrompu.',
        ]);
    }
}
