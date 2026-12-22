<?php

namespace App\Support;

/** Écriture des montants en francs, la même sur tous les écrans de gestion. */
class Montant
{
    /** 1 250 000 FC */
    public static function fc(mixed $montant): string
    {
        return self::nombre($montant).' FC';
    }

    /** 1 250 000 — pour les colonnes dont l'en-tête dit déjà l'unité. */
    public static function nombre(mixed $montant, int $decimales = 0): string
    {
        // L'espace insécable garde « 1 250 000 » sur une seule ligne.
        return str_replace(' ', "\u{00A0}", number_format((float) $montant, $decimales, ',', ' '));
    }

    /** Vide plutôt que zéro : un tableau de zéros ne se lit pas. */
    public static function ouTiret(mixed $montant): string
    {
        return abs((float) $montant) < 0.5 ? '–' : self::nombre($montant);
    }

    /** 1,3 M · 250 k — pour les étiquettes de graphique. */
    public static function court(mixed $montant): string
    {
        $m = (float) $montant;
        [$valeur, $unite] = match (true) {
            abs($m) >= 1e9 => [$m / 1e9, "\u{00A0}Md"],
            abs($m) >= 1e6 => [$m / 1e6, "\u{00A0}M"],
            abs($m) >= 1e3 => [$m / 1e3, "\u{00A0}k"],
            default => [$m, ''],
        };

        return str_replace('.', ',', (string) round($valeur, abs($valeur) < 10 ? 1 : 0)).$unite;
    }

    public static function pourcent(mixed $taux): string
    {
        return $taux === null ? '—' : str_replace('.', ',', (string) round((float) $taux, 1))."\u{00A0}%";
    }
}
