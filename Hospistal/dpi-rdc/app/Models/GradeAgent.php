<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Classification professionnelle : M1, M2, M3… Le niveau de l'agent dans la
 * grille, quel que soit son métier. Son salaire passe avant celui de la
 * catégorie.
 */
class GradeAgent extends Model
{
    use HasUuids;

    protected $table = 'grades_agent';

    protected $fillable = ['code', 'libelle', 'groupe', 'ordre', 'salaire_base', 'devise', 'par_jour', 'est_actif'];

    protected function casts(): array
    {
        return ['est_actif' => 'boolean', 'par_jour' => 'boolean', 'salaire_base' => 'decimal:2'];
    }

    public function agents(): HasMany
    {
        return $this->hasMany(Agent::class, 'grade_agent_id');
    }

    public function baremes(): HasMany
    {
        return $this->hasMany(BaremeGrade::class, 'grade_agent_id');
    }

    /** « M2 — Maîtrise 2 », ou « M2 » quand le nom ne dit rien de plus. */
    public function intitule(): string
    {
        return $this->libelle === $this->code ? $this->code : "{$this->code} — {$this->libelle}";
    }
}
