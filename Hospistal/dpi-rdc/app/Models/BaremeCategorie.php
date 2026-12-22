<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ce que touche — ou se voit retenir — toute une catégorie.
 */
class BaremeCategorie extends Model
{
    use HasUuids;

    protected $table = 'baremes_categorie';

    protected $fillable = ['categorie_agent_id', 'rubrique_paie_id', 'valeur', 'devise'];

    protected function casts(): array
    {
        return ['valeur' => 'decimal:2'];
    }

    public function rubrique(): BelongsTo
    {
        return $this->belongsTo(RubriquePaie::class, 'rubrique_paie_id');
    }

    public function categorie(): BelongsTo
    {
        return $this->belongsTo(CategorieAgent::class, 'categorie_agent_id');
    }
}
