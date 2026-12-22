<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * La part d'une avance reprise sur un bulletin.
 */
class RetenueAvance extends Model
{
    use HasUuids;

    protected $table = 'retenues_avance';

    protected $fillable = ['avance_salaire_id', 'bulletin_paie_id', 'montant'];

    public function avance(): BelongsTo
    {
        return $this->belongsTo(AvanceSalaire::class, 'avance_salaire_id');
    }

    public function bulletin(): BelongsTo
    {
        return $this->belongsTo(BulletinPaie::class, 'bulletin_paie_id');
    }
}
