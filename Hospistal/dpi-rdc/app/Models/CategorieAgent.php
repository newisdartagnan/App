<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Catégorie d'agents : médecins, infirmiers A1, hygiène… avec son salaire de
 * base et son barème de primes.
 */
class CategorieAgent extends Model
{
    use HasUuids;

    protected $table = 'categories_agent';

    protected $fillable = ['code', 'libelle', 'ordre', 'salaire_base', 'devise', 'description', 'est_actif'];

    protected function casts(): array
    {
        return ['est_actif' => 'boolean', 'salaire_base' => 'decimal:2'];
    }

    public function agents(): HasMany
    {
        return $this->hasMany(Agent::class, 'categorie_agent_id');
    }

    public function baremes(): HasMany
    {
        return $this->hasMany(BaremeCategorie::class, 'categorie_agent_id');
    }
}
