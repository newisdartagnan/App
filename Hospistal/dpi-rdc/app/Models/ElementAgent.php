<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Prime ou retenue propre à un agent, sur une durée. Elle remplace celle que
 * sa catégorie prévoit pour la même rubrique.
 */
class ElementAgent extends Model
{
    use HasUuids;

    protected $table = 'elements_agent';

    protected $fillable = ['agent_id', 'rubrique_paie_id', 'valeur', 'devise', 'du', 'au', 'motif'];

    protected function casts(): array
    {
        return ['valeur' => 'decimal:2', 'du' => 'date', 'au' => 'date'];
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
