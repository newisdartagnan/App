<?php

namespace App\Models;

use App\Enums\ModeConsultation;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Demande de consultation du jour (non programmée) : le patient attend qu'un
 * médecin accepte de le recevoir aujourd'hui, au plus tard à au_plus_tard.
 * Aucun attribut n'est « fillable » : tout passe par ConsultationDuJourService,
 * sous verrou.
 */
class DemandeDuJour extends Model
{
    use HasUuids;

    public const EN_ATTENTE = 'en_attente';

    public const ACCEPTEE = 'acceptee';

    public const EXPIREE = 'expiree';

    public const ANNULEE = 'annulee';

    protected $table = 'demandes_du_jour';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'mode' => ModeConsultation::class,
            'au_plus_tard' => 'immutable_datetime',
            'accepte_le' => 'immutable_datetime',
            'close_le' => 'immutable_datetime',
            'medecins_alertes' => 'integer',
        ];
    }

    public function demande(): BelongsTo
    {
        return $this->belongsTo(DemandeConsultation::class, 'demande_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'patient_id');
    }

    public function typeConsultation(): BelongsTo
    {
        return $this->belongsTo(TypeConsultation::class);
    }

    public function medecin(): BelongsTo
    {
        return $this->belongsTo(Medecin::class);
    }

    public function rendezVous(): BelongsTo
    {
        return $this->belongsTo(RendezVous::class);
    }

    public function estEnAttente(): bool
    {
        return $this->statut === self::EN_ATTENTE;
    }
}
