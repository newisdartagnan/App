<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Avance sur salaire, reprise mois après mois sur les bulletins.
 */
class AvanceSalaire extends Model
{
    use HasUuids;

    protected $table = 'avances_salaire';

    protected $fillable = [
        'numero', 'agent_id', 'date_demande', 'montant', 'mensualites', 'premiere_retenue', 'rembourse',
        'motif', 'type', 'statut', 'reponse', 'depense_id', 'demande_par', 'decide_par', 'decide_le',
    ];

    protected function casts(): array
    {
        return ['date_demande' => 'date', 'decide_le' => 'datetime', 'montant' => 'decimal:2', 'rembourse' => 'decimal:2'];
    }

    public const TYPES = ['avance' => 'Avance sur salaire', 'quinzaine' => 'Quinzaine'];

    public const STATUTS = [
        'demandee' => 'À décider', 'approuvee' => 'Accordée, à verser', 'versee' => 'En remboursement',
        'soldee' => 'Remboursée', 'refusee' => 'Refusée',
    ];

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function depense(): BelongsTo
    {
        return $this->belongsTo(Depense::class);
    }

    public function retenues(): HasMany
    {
        return $this->hasMany(RetenueAvance::class);
    }

    public function reste(): float
    {
        return max(0, round((float) $this->montant - (float) $this->rembourse, 2));
    }

    public function mensualite(): float
    {
        return ceil((float) $this->montant / max(1, $this->mensualites));
    }
}
