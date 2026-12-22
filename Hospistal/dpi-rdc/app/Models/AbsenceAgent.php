<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Congé, maladie, formation, absence : du premier au dernier jour inclus.
 */
class AbsenceAgent extends Model
{
    use HasUuids;

    protected $table = 'absences_agent';

    protected $fillable = ['agent_id', 'type', 'du', 'au', 'jours', 'statut', 'motif', 'reponse', 'demande_par', 'decide_par', 'decide_le'];

    protected function casts(): array
    {
        return ['du' => 'date', 'au' => 'date', 'decide_le' => 'datetime'];
    }

    public const TYPES = [
        'annuel' => 'Congé annuel', 'maladie' => 'Maladie', 'maternite' => 'Maternité', 'circonstance' => 'Congé de circonstance',
        'formation' => 'Formation ou mission', 'sans_solde' => 'Congé sans solde', 'injustifiee' => 'Absence injustifiée',
        'mise_a_pied' => 'Mise à pied',
    ];

    /** Ces jours-là ne sont pas payés. */
    public const NON_PAYEES = ['sans_solde', 'injustifiee', 'mise_a_pied'];

    public const STATUTS = ['demandee' => 'À décider', 'approuvee' => 'Accordée', 'refusee' => 'Refusée'];

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function decidePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decide_par');
    }
}
