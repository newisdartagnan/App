<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une ligne d'écriture : un compte, au débit ou au crédit.
 */
class LigneEcriture extends Model
{
    use HasUuids;

    protected $table = 'lignes_ecriture';

    public $timestamps = false;

    protected $fillable = ['ecriture_id', 'compte', 'tiers_type', 'tiers_id', 'libelle', 'debit', 'credit', 'ordre'];

    public function ecriture(): BelongsTo
    {
        return $this->belongsTo(Ecriture::class);
    }

    public function compteComptable(): BelongsTo
    {
        return $this->belongsTo(CompteComptable::class, 'compte', 'numero');
    }
}
