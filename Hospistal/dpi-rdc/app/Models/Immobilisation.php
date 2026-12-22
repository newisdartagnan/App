<?php

namespace App\Models;

use App\Support\PlanComptable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un bien durable de l'hôpital, amorti en ligne droite.
 */
class Immobilisation extends Model
{
    use HasUuids;

    protected $fillable = [
        'code', 'designation', 'categorie', 'date_acquisition', 'valeur', 'duree_mois', 'depense_id', 'equipement_id',
        'service_id', 'numero_serie', 'date_sortie', 'motif_sortie', 'observations',
    ];

    protected function casts(): array
    {
        return ['date_acquisition' => 'date', 'date_sortie' => 'date', 'valeur' => 'decimal:2'];
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function depense(): BelongsTo
    {
        return $this->belongsTo(Depense::class);
    }

    public function equipement(): BelongsTo
    {
        return $this->belongsTo(Equipement::class);
    }

    public static function prochainCode(): string
    {
        $n = static::count() + 1;
        do {
            $code = sprintf('IMM-%04d', $n++);
        } while (static::where('code', $code)->exists());

        return $code;
    }

    public function libelleCategorie(): string
    {
        return PlanComptable::BIENS[$this->categorie][0] ?? $this->categorie;
    }

    public function compteActif(): string
    {
        return (string) (PlanComptable::BIENS[$this->categorie][1] ?? '2480');
    }

    public function compteAmortissement(): ?string
    {
        return PlanComptable::BIENS[$this->categorie][2] ?? null;
    }

    /**
     * Amortissement cumulé à une date : un douzième d'annuité par mois
     * entamé, jusqu'à la fin de la durée ou la sortie du bien.
     */
    public function amortissementCumule(?Carbon $date = null): float
    {
        $date = ($date ?? now())->copy();
        if ($this->date_sortie && $this->date_sortie->lt($date)) {
            $date = $this->date_sortie->copy();
        }
        if ($this->duree_mois <= 0 || $this->compteAmortissement() === null || $date->lt($this->date_acquisition)) {
            return 0.0;
        }
        $mois = ($date->year - $this->date_acquisition->year) * 12 + $date->month - $this->date_acquisition->month + 1;

        return round((float) $this->valeur * min($mois, $this->duree_mois) / $this->duree_mois, 2);
    }

    /** Les livres dotent les mois finis : le registre s'arrête au même jour. */
    public static function arrete(): Carbon
    {
        return now()->startOfMonth()->subDay()->endOfDay();
    }

    public function valeurNette(?Carbon $date = null): float
    {
        if ($this->date_sortie && $this->date_sortie->lte($date ?? now())) {
            return 0.0;
        }

        return round((float) $this->valeur - $this->amortissementCumule($date), 2);
    }
}
