<?php

namespace App\Models;

use App\Support\Montant;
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
        'anomalie', 'depense_id', 'paye_le', 'grade_agent_id', 'grade_libelle', 'devise', 'taux_change', 'net_devise', 'arrondi',
        'envoi_statut', 'envoi_adresse', 'envoi_le', 'envoi_erreur', 'envoi_par',
    ];

    public const ENVOIS = ['en_attente' => 'En cours d\'envoi', 'envoye' => 'Envoyé', 'echec' => 'Échec de l\'envoi'];

    protected function casts(): array
    {
        return ['paye_le' => 'datetime', 'envoi_le' => 'datetime'];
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

    /** Un montant du bulletin dans la monnaie où l'agent est payé. */
    public function enDevise(mixed $montantCdf): float
    {
        return $this->devise === 'CDF' ? (float) $montantCdf : round((float) $montantCdf / max(0.0001, (float) $this->taux_change), 2);
    }

    /** Le même, écrit : « 780,00 » en dollars, « 500 000 » en francs. */
    public function ecrire(mixed $montantCdf): string
    {
        return Montant::nombre($this->enDevise($montantCdf), $this->devise === 'CDF' ? 0 : 2);
    }

    /** « 616,00 USD » · « 559 743 FC » */
    public function netLisible(): string
    {
        return $this->devise === 'CDF' ? Montant::fc($this->net) : Montant::nombre($this->net_devise, 2)."\u{00A0}".$this->devise;
    }

    public function monnaie(): string
    {
        return ['CDF' => 'Francs congolais', 'USD' => 'Dollar américain'][$this->devise] ?? $this->devise;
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
