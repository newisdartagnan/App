<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Certificat médical : numéroté, signé à l'émission, non modifiable (déclencheur en base). */
class CertificatMedical extends Model
{
    use HasUuids;

    public const TYPES = [
        'consultation' => 'Attestation de consultation',
        'repos' => 'Certificat médical de repos',
        'aptitude' => 'Certificat médical d\'aptitude',
    ];

    public const CONCLUSIONS = [
        'apte' => 'Apte',
        'apte_avec_restrictions' => 'Apte avec restrictions',
        'inapte' => 'Inapte',
    ];

    protected $table = 'certificats_medicaux';

    protected $guarded = ['*'];

    /** Le code du QR code ne s'affiche que sur le PDF : jamais sérialisé ailleurs. */
    protected $hidden = ['code_verification'];

    protected function casts(): array
    {
        return [
            'signee_le' => 'immutable_datetime',
            'consultation_le' => 'immutable_date',
            'date_debut' => 'immutable_date',
            'date_fin' => 'immutable_date',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Un certificat ne se modifie pas : en émettre un nouveau.'));
        static::deleting(fn () => throw new LogicException('Un certificat ne se supprime pas.'));
    }

    /** Durée du repos, jours de début et de fin compris. */
    public function jours(): ?int
    {
        return $this->date_debut && $this->date_fin ? (int) $this->date_debut->diffInDays($this->date_fin) + 1 : null;
    }

    public function rendezVous(): BelongsTo
    {
        return $this->belongsTo(RendezVous::class);
    }

    public function medecin(): BelongsTo
    {
        return $this->belongsTo(Medecin::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'patient_id');
    }
}
