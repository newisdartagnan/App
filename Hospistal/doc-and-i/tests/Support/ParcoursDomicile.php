<?php

namespace Tests\Support;

use App\Enums\ModeConsultation;
use App\Models\Medecin;
use App\Models\RendezVous;
use App\Models\ZoneDomicile;
use App\Support\Montant;

/**
 * Visites à domicile pour les tests : communes desservies (frais de
 * déplacement) et médecins qui se déplacent. À utiliser avec
 * ParcoursRendezVous.
 */
trait ParcoursDomicile
{
    protected const ADRESSE = 'Avenue de la Justice 12, quartier Socimat';

    protected const REPERE = 'Portail bleu, en face de la pharmacie';

    /** Les 24 communes existent dès la migration (fermées, sans frais) : on fixe les frais et on ouvre. */
    protected function zone(string $commune = 'Gombe', ?string $frais = '5.00', string $devise = 'USD', bool $active = true): ZoneDomicile
    {
        $zone = ZoneDomicile::where('commune', $commune)->firstOrFail();
        $zone->forceFill(['frais' => $frais, 'devise' => $devise, 'active' => $active])->save();

        return $zone;
    }

    protected function seDeplace(Medecin $medecin, bool $oui = true): Medecin
    {
        $medecin->forceFill(['visites_domicile' => $oui])->save();

        return $medecin;
    }

    /** Fait d'un rendez-vous existant une visite à domicile, frais de déplacement compris dans le prix. */
    protected function enVisiteADomicile(RendezVous $rdv, string $commune = 'Gombe', string $frais = '5.00'): RendezVous
    {
        $rdv->forceFill([
            'mode' => ModeConsultation::Domicile,
            'domicile_commune' => $commune,
            'domicile_adresse' => self::ADRESSE,
            'domicile_repere' => self::REPERE,
            'frais_deplacement' => $frais,
            'prix' => Montant::depuisCentimes(Montant::enCentimes((string) $rdv->prix) + Montant::enCentimes($frais)),
        ])->save();

        return $rdv->fresh();
    }
}
