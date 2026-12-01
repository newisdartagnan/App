<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Résumé de fin de consultation pour le patient : signé, non modifiable ; une correction est un nouveau résumé. */
class ResumeConsultation extends Model
{
    use HasUuids;

    public const CHAMPS = ['synthese', 'conseils', 'signes_alerte', 'controle'];

    protected $table = 'resumes_consultation';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['signe_le' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Un résumé ne se modifie pas : en envoyer un nouveau.'));
        static::deleting(fn () => throw new LogicException('Un résumé ne se supprime pas.'));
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
