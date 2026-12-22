<?php

namespace App\Models;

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

    public const SENS = ['gain' => 'Gain', 'retenue' => 'Retenue'];

    public const MODES = [
        'fixe' => 'Montant fixe', 'pourcentage' => '% du salaire de base',
        'unite' => 'Prix × quantité du mois', 'par_enfant' => 'Montant par enfant à charge',
    ];
}
