<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Reconnaissance de dette : le patient s'engage à payer en plusieurs fois.
 */
class EngagementPaiement extends Model
{
    use HasUuids;

    protected $table = 'engagements_paiement';

    protected $fillable = [
        'numero', 'patient_id', 'date_engagement', 'montant_cdf', 'echeances', 'garant_nom', 'garant_telephone',
        'observations', 'statut', 'user_id',
    ];

    protected function casts(): array
    {
        return ['date_engagement' => 'date', 'echeances' => 'array', 'montant_cdf' => 'decimal:2'];
    }

    public const STATUTS = ['en_cours' => 'En cours', 'solde' => 'Tenu', 'annule' => 'Annulé'];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
