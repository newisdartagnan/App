<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Recette attendue dans l'année pour un type de prestation.
 */
class BudgetRecette extends Model
{
    use HasUuids;

    protected $table = 'budgets_recettes';

    protected $fillable = ['annee', 'type', 'montant_prevu_cdf'];
}
