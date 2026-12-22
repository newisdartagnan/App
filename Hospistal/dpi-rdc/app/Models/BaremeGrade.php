<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ce que touche — ou se voit retenir — toute une classification.
 */
class BaremeGrade extends Model
{
    use HasUuids;

    protected $table = 'baremes_grade';

    protected $fillable = ['grade_agent_id', 'rubrique_paie_id', 'valeur', 'devise'];

    protected function casts(): array
    {
        return ['valeur' => 'decimal:2'];
    }

    public function rubrique(): BelongsTo
    {
        return $this->belongsTo(RubriquePaie::class, 'rubrique_paie_id');
    }

    public function grade(): BelongsTo
    {
        return $this->belongsTo(GradeAgent::class, 'grade_agent_id');
    }
}
