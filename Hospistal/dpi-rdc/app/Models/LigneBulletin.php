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

    /** « 10 % » pour un taux, « 4 » pour des gardes ou des enfants. */
    public function tauxLisible(): string
    {
        // Un salaire de base entier n'a pas besoin de son « 100 % ».
        if ($this->taux === null || ($this->code === 'BASE' && (float) $this->taux === 100.0)) {
            return '';
        }
        $quantite = $this->rubrique_paie_id !== null && $this->rubrique?->mode !== 'pourcentage';

        return rtrim(rtrim(number_format((float) $this->taux, 2, ',', ' '), '0'), ',').($quantite ? '' : "\u{00A0}%");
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
