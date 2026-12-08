<?php

namespace App\Services\Administration;

use App\Models\User;
use App\Models\ZoneDomicile;
use App\Support\Montant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Visites à domicile (ADM-01) : frais de déplacement et ouverture de chaque
 * commune de Kinshasa.
 *
 * - Une commune ne s'ouvre qu'avec des frais fixés (zéro : déplacement
 *   offert, décision possible) ; la base le garantit aussi.
 * - Fermer une commune garde ses frais pour une réouverture.
 * - Un changement ne touche pas les visites déjà réservées : leurs frais
 *   sont figés à la réservation (RG-13).
 * - Chaque changement va au journal d'administration, dans sa transaction,
 *   avec l'ancienne et la nouvelle valeur.
 */
final class ZonesDomicileService
{
    public function __construct(private readonly JournalAdministration $journal) {}

    /**
     * @param  array{frais?: ?string, devise?: ?string, active?: bool|string|int}  $donnees
     * @return bool vrai si quelque chose a changé (un second envoi identique ne change rien)
     *
     * @throws ValidationException
     */
    public function modifier(User $admin, ZoneDomicile $zone, array $donnees): bool
    {
        $devise = (string) ($donnees['devise'] ?? '');
        if (! in_array($devise, ReferentielTarifsService::DEVISES, true)) {
            throw ValidationException::withMessages(['devise' => 'Choisissez USD ou CDF.']);
        }
        $frais = self::normaliserFrais($donnees['frais'] ?? null, $devise);
        $active = filter_var($donnees['active'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($active && $frais === null) {
            throw ValidationException::withMessages(['frais' => 'Fixez les frais de déplacement avant d\'ouvrir la commune.']);
        }

        return DB::transaction(function () use ($admin, $zone, $frais, $devise, $active) {
            $z = ZoneDomicile::whereKey($zone->id)->lockForUpdate()->firstOrFail();
            $avant = ['frais' => $z->frais === null ? null : (string) $z->frais, 'devise' => $z->devise, 'active' => $z->active];

            $z->forceFill(['frais' => $frais, 'devise' => $devise, 'active' => $active]);
            if (! $z->isDirty()) {
                return false;
            }
            $z->save();

            $this->journal->consigner($admin, 'zone_domicile.modifier', $z, [
                'commune' => $z->commune,
                'ancien_frais' => $avant['frais'],
                'nouveau_frais' => $frais,
                'ancienne_devise' => $avant['devise'],
                'nouvelle_devise' => $devise,
                'ancien_actif' => $avant['active'],
                'actif' => $active,
            ]);

            return true;
        });
    }

    /**
     * Frais saisis (« 5 », « 5,50 », « 15 000 ») ramenés à « 5.50 » par
     * Montant, jamais par un flottant. Vide : pas de frais. Zéro accepté.
     *
     * @throws ValidationException
     */
    public static function normaliserFrais(?string $saisie, string $devise): ?string
    {
        $saisie = trim(str_replace([' ', "\u{202F}", "\u{00A0}"], '', (string) $saisie));
        if ($saisie === '') {
            return null;
        }

        try {
            $centimes = Montant::enCentimes(str_replace(',', '.', $saisie));
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['frais' => 'Frais illisibles : écrivez par exemple 5 ou 5.50.']);
        }

        if ($centimes < 0) {
            throw ValidationException::withMessages(['frais' => 'Les frais ne peuvent pas être négatifs.']);
        }
        if ($devise === 'CDF' && $centimes % 100 !== 0) {
            throw ValidationException::withMessages(['frais' => 'Le franc congolais se compte sans centimes.']);
        }
        if ($centimes > 99_999_999_99) {
            throw ValidationException::withMessages(['frais' => 'Frais trop élevés.']);
        }

        return Montant::depuisCentimes($centimes);
    }
}
