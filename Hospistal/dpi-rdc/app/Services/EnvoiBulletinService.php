<?php

namespace App\Services;

use App\Jobs\EnvoyerBulletin;
use App\Models\BulletinPaie;
use App\Models\PeriodePaie;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Le bulletin en PDF, et son envoi à l'agent.
 *
 * Un bulletin dit combien gagne quelqu'un : il part à la seule adresse notée
 * sur la fiche de l'agent, une fois la paie validée, et le message lui-même
 * ne cite aucun montant.
 */
class EnvoiBulletinService
{
    /** L'hôpital a-t-il branché un serveur de messagerie ? */
    public function pret(): bool
    {
        return ! in_array(config('mail.default'), ['log', 'array', null], true) && $this->expediteur() !== null;
    }

    public function expediteur(): ?string
    {
        $adresse = (string) config('mail.from.address');

        return $adresse === '' || str_ends_with($adresse, '@example.com') ? null : $adresse;
    }

    public function pdf(BulletinPaie $bulletin): string
    {
        $bulletin->loadMissing(['lignes.rubrique', 'agent', 'periode', 'service']);

        // Seules les lettres employées partent avec le document : trente
        // kilo-octets au lieu de neuf cents, sur des connexions lentes.
        return Pdf::loadView('pdf.bulletin-paie', ['b' => $bulletin, 'periode' => $bulletin->periode])
            ->setPaper('a4')->setOption('isFontSubsettingEnabled', true)->output();
    }

    public function telecharger(BulletinPaie $bulletin): Response
    {
        return response($this->pdf($bulletin), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->nomFichier($bulletin).'"',
            // Le poste est souvent partagé : rien ne reste en cache.
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function nomFichier(BulletinPaie $bulletin): string
    {
        return 'bulletin-'.$bulletin->periode->mois.'-'.Str::slug($bulletin->agent?->matricule ?? $bulletin->numero).'.pdf';
    }

    public function envoyer(BulletinPaie $bulletin): void
    {
        $this->exigerEnvoiPossible($bulletin->periode);
        if (blank($bulletin->agent?->email)) {
            throw new \RuntimeException('Cet agent n\'a pas d\'adresse électronique : complétez sa fiche.');
        }
        $this->mettreEnRoute($bulletin);
    }

    /** Tous ceux qui ont une adresse et n'ont pas encore reçu le leur. */
    public function envoyerTous(PeriodePaie $periode): int
    {
        $this->exigerEnvoiPossible($periode);
        $bulletins = $this->aEnvoyer($periode)->with('agent')->orderBy('numero')->get();
        $bulletins->each(fn (BulletinPaie $b) => $this->mettreEnRoute($b));

        return $bulletins->count();
    }

    private function aEnvoyer(PeriodePaie $periode)
    {
        return $periode->bulletins()->where(fn ($q) => $q->whereNull('envoi_statut')->orWhere('envoi_statut', 'echec'))
            ->whereHas('agent', fn ($q) => $q->where('email', '<>', ''));
    }

    /** @return array{envoyes: int, en_route: int, echecs: int, restants: int, sans_adresse: int} */
    public function bilan(PeriodePaie $periode): array
    {
        $parStatut = $periode->bulletins()->toBase()->selectRaw('envoi_statut, COUNT(*) AS n')->groupBy('envoi_statut')->pluck('n', 'envoi_statut');

        return [
            'envoyes' => (int) ($parStatut['envoye'] ?? 0), 'en_route' => (int) ($parStatut['en_attente'] ?? 0), 'echecs' => (int) ($parStatut['echec'] ?? 0),
            'restants' => $this->aEnvoyer($periode)->count(),
            'sans_adresse' => $periode->bulletins()->whereHas('agent', fn ($q) => $q->whereNull('email')->orWhere('email', ''))->count(),
        ];
    }

    /** Un message d'essai, tout de suite : l'erreur du serveur se lit à l'écran. */
    public function essayer(string $adresse): void
    {
        if (! $this->pret()) {
            throw new \RuntimeException('Aucun serveur de messagerie n\'est réglé dans le fichier .env.');
        }
        $etablissement = config('dpi.establishment_name', config('app.name'));
        try {
            Mail::raw("Ce message confirme que {$etablissement} peut envoyer les bulletins de paie depuis son application.",
                fn ($m) => $m->to($adresse)->subject("Essai d'envoi — {$etablissement}"));
        } catch (\Throwable $e) {
            throw new \RuntimeException('L\'envoi a échoué : '.self::erreurLisible($e));
        }
    }

    private function exigerEnvoiPossible(PeriodePaie $periode): void
    {
        if ($periode->estModifiable()) {
            throw new \RuntimeException('Cette paie n\'est pas validée : ses bulletins peuvent encore changer.');
        }
        if (! $this->pret()) {
            throw new \RuntimeException('L\'envoi par courriel n\'est pas encore réglé : voyez « Taux et réglages ».');
        }
    }

    private function mettreEnRoute(BulletinPaie $bulletin): void
    {
        $bulletin->update([
            'envoi_statut' => 'en_attente', 'envoi_adresse' => $bulletin->agent->email, 'envoi_le' => null, 'envoi_erreur' => null, 'envoi_par' => auth()->id(),
        ]);
        try {
            EnvoyerBulletin::dispatch($bulletin->id);
        } catch (\Throwable $e) {
            // Sans file d'attente, l'envoi se fait ici même et son erreur
            // remonte : elle se note sur ce bulletin, les suivants partent.
            $bulletin->update(['envoi_statut' => 'echec', 'envoi_erreur' => self::erreurLisible($e)]);
        }
    }

    public static function erreurLisible(\Throwable $e): string
    {
        return Str::limit(trim(preg_replace('/\s+/', ' ', $e->getMessage())), 240);
    }
}
