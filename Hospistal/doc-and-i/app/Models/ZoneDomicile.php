<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Commune de Kinshasa et ses frais de déplacement pour une visite à
 * domicile. Les 24 communes sont créées par la migration, fermées et sans
 * frais ; rien n'est « fillable » : seul ZonesDomicileService les modifie,
 * avec le journal d'administration.
 */
class ZoneDomicile extends Model
{
    use HasUuids;

    protected $table = 'zones_domicile';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['frais' => 'decimal:2', 'active' => 'boolean'];
    }

    /** Communes où un patient peut demander une visite : ouvertes (la base exige alors des frais). */
    public function scopeDesservies(Builder $requete, ?string $devise = null): Builder
    {
        return $requete->where('active', true)->whereNotNull('frais')
            ->when($devise, fn (Builder $q) => $q->where('devise', $devise))
            ->orderBy('commune');
    }
}
