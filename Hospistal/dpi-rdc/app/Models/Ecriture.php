<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Une écriture en partie double.
 *
 * Les écritures automatiques se recalculent à partir des pièces tant que le
 * mois est ouvert. Une écriture validée ne change plus : on l'extourne.
 */
class Ecriture extends Model
{
    use HasUuids;

    protected $table = 'ecritures';

    protected $fillable = [
        'numero', 'journal', 'date_ecriture', 'libelle', 'piece', 'est_automatique', 'statut',
        'extourne_id', 'saisie_par', 'validee_par', 'validee_at',
    ];

    protected function casts(): array
    {
        return ['date_ecriture' => 'date', 'est_automatique' => 'boolean', 'validee_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (Ecriture $e) {
            if ($e->getOriginal('statut') === 'validee') {
                throw new LogicException("L'écriture {$e->numero} est validée : elle ne se modifie plus. Extournez-la.");
            }
        });
        static::deleting(function (Ecriture $e) {
            if ($e->getOriginal('statut') === 'validee') {
                throw new LogicException("L'écriture {$e->numero} est validée : elle ne se supprime pas. Extournez-la.");
            }
        });
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(LigneEcriture::class)->orderBy('ordre');
    }

    public function saisiePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'saisie_par');
    }

    public function valideePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validee_par');
    }

    public function extourneDe(): BelongsTo
    {
        return $this->belongsTo(Ecriture::class, 'extourne_id');
    }

    public function total(): float
    {
        return (float) $this->lignes->sum('debit');
    }
}
