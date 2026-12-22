<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une ligne du bulletin : gain, retenue, ou charge de l'hôpital.
 */
class LigneBulletin extends Model
{
    use HasUuids;

    protected $table = 'lignes_bulletin';

    public $timestamps = false;

    protected $fillable = ['bulletin_paie_id', 'rubrique_paie_id', 'code', 'libelle', 'sens', 'base', 'taux', 'montant', 'ordre'];

    /**
     * Le temps et le prix d'une ligne : 26 jours à 30,00, quatre gardes à
     * 10 000. Rien pour ce qui se paie au mois ou se retient d'un bloc.
     *
     * @return array{0: float, 1: float}|null quantité, prix unitaire en francs
     */
    public function tempsEtTaux(BulletinPaie $bulletin): ?array
    {
        $jours = (float) $bulletin->jours_payes;
        $mode = $this->rubrique?->mode;

        return match (true) {
            in_array($mode, ['unite', 'par_enfant', 'par_jour'], true) => [(float) $this->taux, (float) $this->base],
            $this->code === 'BASE', in_array($mode, RubriquePaie::EN_POURCENT, true) && $this->sens === 'gain' && $this->rubrique->proratisee => $jours > 0 ? [$jours, (float) $this->montant / $jours] : null,
            default => null,
        };
    }

    public function rubrique(): BelongsTo
    {
        return $this->belongsTo(RubriquePaie::class, 'rubrique_paie_id');
    }

    public function bulletin(): BelongsTo
    {
        return $this->belongsTo(BulletinPaie::class, 'bulletin_paie_id');
    }
}
