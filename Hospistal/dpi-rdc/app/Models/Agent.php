<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un membre du personnel, qu'il ait ou non un compte dans l'application :
 * le gardien et la lavandière sont payés, eux aussi.
 */
class Agent extends Model
{
    use HasUuids;

    protected $fillable = [
        'establishment_id', 'user_id', 'matricule', 'nom', 'postnom', 'prenom', 'sexe', 'date_naissance', 'lieu_naissance',
        'etat_civil', 'telephone', 'email', 'adresse', 'personne_a_prevenir', 'personnes_a_charge', 'enfants_a_charge',
        'categorie_agent_id', 'grade_agent_id', 'service_id', 'fonction', 'regime', 'date_embauche', 'date_sortie', 'motif_sortie', 'statut',
        'numero_cnss', 'numero_ordre', 'soumis_cnss', 'soumis_ipr', 'salaire_base', 'devise_salaire', 'devise_paie',
        'mode_paiement', 'banque', 'numero_compte', 'numero_mobile_money', 'observations',
    ];

    protected function casts(): array
    {
        return [
            'date_naissance' => 'date', 'date_embauche' => 'date', 'date_sortie' => 'date',
            'soumis_cnss' => 'boolean', 'soumis_ipr' => 'boolean', 'salaire_base' => 'decimal:2',
        ];
    }

    public const REGIMES = [
        'contractuel' => 'Contractuel de l\'hôpital', 'etat' => 'Agent de l\'État (prime locale)',
        'journalier' => 'Journalier', 'stagiaire' => 'Stagiaire',
    ];

    public const STATUTS = ['actif' => 'En service', 'suspendu' => 'Suspendu', 'sorti' => 'Sorti'];

    public const MODES_PAIEMENT = ['especes' => 'Espèces', 'virement' => 'Virement bancaire', 'mobile_money' => 'Mobile money'];

    public const ETATS_CIVILS = ['celibataire' => 'Célibataire', 'marie' => 'Marié(e)', 'divorce' => 'Divorcé(e)', 'veuf' => 'Veuf / veuve'];

    public function categorie(): BelongsTo
    {
        return $this->belongsTo(CategorieAgent::class, 'categorie_agent_id');
    }

    /** Sa classification professionnelle : M1, M2, M3… */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(GradeAgent::class, 'grade_agent_id');
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function contrats(): HasMany
    {
        return $this->hasMany(ContratAgent::class)->orderByDesc('date_debut');
    }

    public function absences(): HasMany
    {
        return $this->hasMany(AbsenceAgent::class)->orderByDesc('du');
    }

    public function elements(): HasMany
    {
        return $this->hasMany(ElementAgent::class);
    }

    public function avances(): HasMany
    {
        return $this->hasMany(AvanceSalaire::class)->orderByDesc('date_demande');
    }

    public function bulletins(): HasMany
    {
        return $this->hasMany(BulletinPaie::class);
    }

    public function getNomCompletAttribute(): string
    {
        return trim(implode(' ', array_filter([mb_strtoupper($this->nom), $this->postnom ? mb_strtoupper($this->postnom) : null, $this->prenom])));
    }

    /** Où verser le salaire : compte bancaire ou numéro mobile money. */
    public function coordonneesPaiement(): ?string
    {
        return match ($this->mode_paiement) {
            'virement' => trim(($this->banque ?? '').' '.($this->numero_compte ?? '')) ?: null,
            'mobile_money' => $this->numero_mobile_money ?: null,
            default => null,
        };
    }

    /** Un agent de l'État ou un stagiaire ne touche ici que ses primes. */
    public function sansSalaireDeGrille(): bool
    {
        return $this->salaire_base === null && in_array($this->regime, ['etat', 'stagiaire'], true);
    }

    /**
     * D'où vient son salaire de base : le sien, sinon celui de sa
     * classification, sinon celui de sa catégorie.
     *
     * @return array{montant: float, devise: string, par_jour: bool, origine: string}
     */
    public function salaireDeBase(): array
    {
        $grade = $this->grade;

        return match (true) {
            $this->salaire_base !== null => ['montant' => (float) $this->salaire_base, 'devise' => $this->devise_salaire ?: 'CDF', 'par_jour' => false, 'origine' => 'agent'],
            $this->sansSalaireDeGrille() => ['montant' => 0.0, 'devise' => 'CDF', 'par_jour' => false, 'origine' => 'regime'],
            $grade && (float) $grade->salaire_base > 0 => ['montant' => (float) $grade->salaire_base, 'devise' => $grade->devise, 'par_jour' => $grade->par_jour, 'origine' => 'grade'],
            default => ['montant' => (float) ($this->categorie?->salaire_base ?? 0), 'devise' => $this->categorie?->devise ?? 'CDF', 'par_jour' => false, 'origine' => 'categorie'],
        };
    }

    /** Années de service révolues. */
    public function anciennete(): ?int
    {
        return $this->date_embauche ? (int) $this->date_embauche->diffInYears($this->date_sortie ?? now()) : null;
    }
}
