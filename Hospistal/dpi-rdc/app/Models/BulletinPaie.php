<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Le bulletin d'un agent pour un mois. Il recopie sa situation du moment :
 * une promotion en mars ne réécrit pas le bulletin de janvier.
 */
class BulletinPaie extends Model
{
    use HasUuids;

    protected $table = 'bulletins_paie';

    protected $fillable = [
        'numero', 'periode_paie_id', 'agent_id', 'categorie_agent_id', 'categorie_libelle', 'service_id', 'fonction',
        'mode_paiement', 'coordonnees_paiement', 'jours_ouvrables', 'jours_payes', 'salaire_base', 'brut', 'base_cnss',
        'base_imposable', 'cnss_agent', 'ipr', 'avances', 'autres_retenues', 'net', 'cnss_patronale', 'inpp', 'onem',
        'anomalie', 'depense_id', 'paye_le',
    ];

    protected function casts(): array
    {
        return ['paye_le' => 'datetime'];
    }

    public function periode(): BelongsTo
    {
        return $this->belongsTo(PeriodePaie::class, 'periode_paie_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function categorie(): BelongsTo
    {
        return $this->belongsTo(CategorieAgent::class, 'categorie_agent_id');
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function depense(): BelongsTo
    {
        return $this->belongsTo(Depense::class);
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(LigneBulletin::class, 'bulletin_paie_id')->orderBy('ordre');
    }

    public function totalRetenues(): float
    {
        return (float) $this->cnss_agent + (float) $this->ipr + (float) $this->avances + (float) $this->autres_retenues;
    }

    public function chargesPatronales(): float
    {
        return (float) $this->cnss_patronale + (float) $this->inpp + (float) $this->onem;
    }

    /** Ce que l'agent coûte vraiment à l'hôpital ce mois-là. */
    public function coutTotal(): float
    {
        return (float) $this->brut + $this->chargesPatronales();
    }
}
