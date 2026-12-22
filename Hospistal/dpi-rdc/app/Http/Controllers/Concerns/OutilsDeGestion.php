<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Ce que partagent les écrans de comptabilité, de personnel et de paie. */
trait OutilsDeGestion
{
    /** La direction voit tout ; les autres, selon leurs permissions. */
    private function autoriser(string ...$droits): void
    {
        abort_unless($this->peut(...$droits), 403, 'Votre rôle ne donne pas accès à cet écran.');
    }

    private function peut(string ...$droits): bool
    {
        $u = auth()->user();

        return (bool) ($u?->hasAnyRole(['super_admin', 'directeur']) || collect($droits)->contains(fn ($d) => $u?->can($d)));
    }

    /** Exécute une opération ; une règle de gestion enfreinte devient un message. */
    private function tenter(callable $action, string|callable $succes, ?string $vers = null): RedirectResponse
    {
        try {
            $resultat = $action();
        } catch (\RuntimeException|\LogicException $e) {
            // Une erreur de base n'est pas une règle de gestion : elle remonte.
            if ($e instanceof \PDOException) {
                throw $e;
            }

            return back()->withInput()->with('error', $e->getMessage());
        }

        $message = is_callable($succes) ? $succes($resultat) : $succes;

        return ($vers ? redirect($vers) : back())->with('success', $message);
    }

    /**
     * Période demandée, remise dans l'ordre. Une date illisible retombe sur
     * la valeur par défaut plutôt que sur une page d'erreur.
     *
     * @return array{0: string, 1: string}
     */
    private function periode(Request $request, ?string $du = null, ?string $au = null): array
    {
        $lire = function (?string $valeur, string $defaut) {
            try {
                return filled($valeur) ? Carbon::createFromFormat('!Y-m-d', $valeur)->toDateString() : $defaut;
            } catch (\Throwable) {
                return $defaut;
            }
        };
        $debut = $lire($request->query('du'), $du ?? now()->startOfMonth()->toDateString());
        $fin = $lire($request->query('au'), $au ?? now()->toDateString());

        return $debut <= $fin ? [$debut, $fin] : [$fin, $debut];
    }

    private function moisDemande(Request $request, string $cle = 'mois', ?string $defaut = null): string
    {
        $mois = (string) $request->query($cle, '');

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mois) ? $mois : ($defaut ?? now()->format('Y-m'));
    }

    private function annee(Request $request): int
    {
        return max(2000, min(2100, (int) $request->query('annee', now()->year)));
    }

    /**
     * Un tableau lisible par Excel : séparateur point-virgule, accents gardés.
     *
     * @param  iterable<int, array<int, mixed>>  $lignes
     */
    private function csv(string $nom, array $entetes, iterable $lignes): StreamedResponse
    {
        return response()->streamDownload(function () use ($entetes, $lignes) {
            $f = fopen('php://output', 'w');
            fwrite($f, "\xEF\xBB\xBF");
            fputcsv($f, $entetes, ';');
            foreach ($lignes as $ligne) {
                fputcsv($f, array_map(fn ($v) => match (true) {
                    is_float($v) => str_replace('.', ',', (string) round($v, 2)),
                    // Un texte commençant par « = » s'exécuterait dans le tableur.
                    is_string($v) && $v !== '' && str_contains('=+-@', $v[0]) && ! is_numeric($v) => "'".$v,
                    default => $v,
                }, $ligne), ';');
            }
            fclose($f);
        }, $nom.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
