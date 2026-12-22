<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Un compte du plan comptable.
 */
class CompteComptable extends Model
{
    use HasUuids;

    protected $table = 'comptes_comptables';

    protected $fillable = ['numero', 'libelle', 'est_actif'];

    protected function casts(): array
    {
        return ['est_actif' => 'boolean'];
    }

    public function classe(): int
    {
        return (int) substr($this->numero, 0, 1);
    }
}
