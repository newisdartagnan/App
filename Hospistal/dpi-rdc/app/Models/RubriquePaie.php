<?php

namespace App\Models;

use App\Support\Montant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Une ligne de bulletin : prime, indemnité ou retenue.
 */
class RubriquePaie extends Model
{
    use HasUuids;

    protected $table = 'rubriques_paie';

    protected $fillable = ['code', 'libelle', 'sens', 'mode', 'imposable', 'cotisable', 'proratisee', 'a_reverser', 'ordre', 'est_actif'];

    protected function casts(): array
    {
        return ['imposable' => 'boolean', 'cotisable' => 'boolean', 'proratisee' => 'boolean', 'a_reverser' => 'boolean', 'est_actif' => 'boolean'];
    }

    /** « 10 % » pour un taux, « 30,00 USD par jour » pour un montant. */
    public function valeurLisible(mixed $valeur, ?string $devise): string
    {
        if (in_array($this->mode, self::EN_POURCENT, true)) {
            return str_replace('.', ',', (string) round((float) $valeur, 2))."\u{00A0}%".($this->mode === 'par_annee' ? ' par an' : '');
        }

        return Montant::nombre($valeur, $devise === 'USD' ? 2 : 0)."\u{00A0}{$devise}".($this->mode === 'par_jour' ? ' par jour' : '');
    }

    /** Codes des lignes que le calcul pose lui-même. */
    public const RESERVES = ['BASE', 'CNSS', 'IPR', 'AVANCE', 'QUINZ', 'ARRONDI', 'CNSSP', 'INPP', 'ONEM'];

    /** Ces modes attendent un pourcentage, pas un montant. */
    public const EN_POURCENT = ['pourcentage', 'par_annee'];

    public const SENS = ['gain' => 'Gain', 'retenue' => 'Retenue'];

    public const MODES = [
        'fixe' => 'Montant fixe', 'pourcentage' => '% du salaire de base',
        'unite' => 'Prix × quantité du mois', 'par_enfant' => 'Montant par enfant à charge',
        'par_jour' => 'Montant par jour payé', 'par_annee' => '% du salaire de base par année de service',
    ];
}
