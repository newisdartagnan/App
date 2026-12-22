<?php

namespace App\Services\RendezVous;

/**
 * Où le médecin doit se rendre : commune desservie, adresse et repère donnés
 * par le patient à la réservation. Texte nettoyé ici (espaces, fins de
 * ligne) ; la commune est vérifiée par ReservationService sous verrou.
 */
final class VisiteDomicile
{
    public function __construct(
        public readonly string $commune,
        public readonly string $adresse,
        public readonly ?string $repere = null,
    ) {}

    /** @param  array{commune?: ?string, adresse?: ?string, repere?: ?string}  $donnees */
    public static function depuis(array $donnees): self
    {
        $repere = self::texte($donnees['repere'] ?? null);

        return new self(
            trim((string) ($donnees['commune'] ?? '')),
            self::texte($donnees['adresse'] ?? null),
            $repere === '' ? null : $repere,
        );
    }

    private static function texte(?string $valeur): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", (string) $valeur));
    }
}
