<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ce qui change d'un mois à l'autre : gardes, heures, prime exceptionnelle.
 */
class VariablePaie extends Model
{
    use HasUuids;

    protected $table = 'variables_paie';

    protected $fillable = ['agent_id', 'mois', 'rubrique_paie_id', 'quantite', 'valeur', 'devise', 'motif', 'saisi_par'];

    protected function casts(): array
    {
        return ['quantite' => 'decimal:2', 'valeur' => 'decimal:2'];
    }

    public function rubrique(): BelongsTo
    {
        return $this->belongsTo(RubriquePaie::class, 'rubrique_paie_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }
}
