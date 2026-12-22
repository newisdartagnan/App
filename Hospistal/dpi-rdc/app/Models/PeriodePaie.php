<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * La paie d'un mois : en préparation, validée, puis payée.
 */
class PeriodePaie extends Model
{
    use HasUuids;

    protected $table = 'periodes_paie';

    protected $fillable = [
        'mois', 'statut', 'parametres', 'effectif', 'total_brut', 'total_retenues', 'total_net', 'total_charges_patronales',
        'observations', 'preparee_par', 'validee_par', 'validee_at',
    ];

    protected function casts(): array
    {
        return ['parametres' => 'array', 'validee_at' => 'datetime'];
    }

    public const STATUTS = ['brouillon' => 'En préparation', 'validee' => 'Validée, à payer', 'payee' => 'Payée'];

    public function bulletins(): HasMany
    {
        return $this->hasMany(BulletinPaie::class);
    }

    public function depenses(): HasMany
    {
        return $this->hasMany(Depense::class);
    }

    public function prepareePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'preparee_par');
    }

    public function valideePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validee_par');
    }

    public function libelleMois(): string
    {
        return Carbon::createFromFormat('Y-m-d', $this->mois.'-01')->locale('fr')->translatedFormat('F Y');
    }

    /** « d'octobre 2026 », « de novembre 2026 ». */
    public function duMois(): string
    {
        $mois = $this->libelleMois();

        return (in_array($mois[0], ['a', 'o'], true) ? "d'" : 'de ').$mois;
    }

    public function debut(): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $this->mois.'-01')->startOfDay();
    }

    public function fin(): Carbon
    {
        return $this->debut()->endOfMonth();
    }

    public function estModifiable(): bool
    {
        return $this->statut === 'brouillon';
    }
}
