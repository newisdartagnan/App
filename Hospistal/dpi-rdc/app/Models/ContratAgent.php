<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Contrat ou affectation d'un agent.
 */
class ContratAgent extends Model
{
    use HasUuids;

    protected $table = 'contrats_agent';

    protected $fillable = ['agent_id', 'type', 'reference', 'date_debut', 'date_fin', 'fin_essai', 'document_path', 'observations', 'saisi_par'];

    protected function casts(): array
    {
        return ['date_debut' => 'date', 'date_fin' => 'date', 'fin_essai' => 'date'];
    }

    public const TYPES = [
        'cdi' => 'Durée indéterminée', 'cdd' => 'Durée déterminée', 'affectation' => 'Affectation de l\'État',
        'journalier' => 'Engagement journalier', 'stage' => 'Stage', 'prestation' => 'Prestation de service',
    ];

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function enCours(): bool
    {
        return $this->date_debut->lte(today()) && ($this->date_fin === null || $this->date_fin->gte(today()));
    }
}
