<?php

namespace App\Models;

use App\Enums\ModeConsultation;
use App\Enums\StatutRendezVous;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * Un rendez-vous. Aucun attribut n'est « fillable » : tout passe par le
 * service de réservation, et le statut ne change que par transitionVers().
 */
class RendezVous extends Model
{
    use HasUuids;

    protected $table = 'rendez_vous';

    protected $guarded = ['*'];

    /** Consultation par téléphone : le médecin appelle le patient, pas d'appel vidéo. */
    public function estParTelephone(): bool
    {
        return $this->mode === ModeConsultation::Telephone;
    }

    /** Consultation du jour : née de l'acceptation d'une demande non programmée, hors des plages du médecin. */
    public function estDuJour(): bool
    {
        return $this->demande_du_jour_id !== null;
    }

    /** Visite à domicile : le médecin se déplace chez le patient, pas d'appel vidéo. */
    public function estADomicile(): bool
    {
        return $this->mode === ModeConsultation::Domicile;
    }

    /**
     * Téléphone ou domicile : aucune présence mesurée, le médecin déclare le
     * début (appel répondu, arrivée) et le patient peut le contester.
     */
    public function sansAppelVideo(): bool
    {
        return $this->mode !== null && $this->mode !== ModeConsultation::Video;
    }

    protected function casts(): array
    {
        return [
            'statut' => StatutRendezVous::class,
            'mode' => ModeConsultation::class,
            'debut' => 'immutable_datetime',
            'fin' => 'immutable_datetime',
            'expire_le' => 'immutable_datetime',
            'annule_le' => 'immutable_datetime',
            'rappel_24h_envoye_le' => 'immutable_datetime',
            'rappel_1h_envoye_le' => 'immutable_datetime',
            'prix' => 'decimal:2',
            // Visite à domicile : adresse et repère chiffrés en base (une copie de la base ne les livre pas).
            'domicile_adresse' => 'encrypted',
            'domicile_repere' => 'encrypted',
            'frais_deplacement' => 'decimal:2',
            'reports' => 'integer',
            'taux_remboursement' => 'integer',
        ];
    }

    /**
     * Seul chemin pour changer le statut : refuse toute transition interdite
     * (StatutRendezVous::transitionsAutorisees). À appeler sous verrou
     * (lockForUpdate) dans une transaction.
     */
    public function transitionVers(StatutRendezVous $cible): void
    {
        if (! $this->statut->peutPasserA($cible)) {
            throw new LogicException("Rendez-vous {$this->id} : transition interdite de {$this->statut->value} vers {$cible->value}.");
        }

        $this->statut = $cible;
    }

    /**
     * RG-03, seul chemin d'un rendez-vous expiré vers « confirmé » : un
     * paiement encaissé après la libération du créneau, quand ce créneau est
     * encore libre. Le tableau des transitions garde Expire comme état final ;
     * cette reprise n'est appelée que par ReservationService::confirmerApresPaiement,
     * sous verrou du médecin, après vérification du créneau.
     */
    public function reprendreApresPaiementTardif(): void
    {
        if ($this->statut !== StatutRendezVous::Expire) {
            throw new LogicException("Rendez-vous {$this->id} : seule une attente expirée se reprend après paiement ({$this->statut->value}).");
        }

        $this->statut = StatutRendezVous::Confirme;
    }

    /** La salle de consultation (une par rendez-vous, créée à l'ouverture). */
    public function consultation(): HasOne
    {
        return $this->hasOne(Consultation::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'patient_id');
    }

    public function medecin(): BelongsTo
    {
        return $this->belongsTo(Medecin::class);
    }

    public function demande(): BelongsTo
    {
        return $this->belongsTo(DemandeConsultation::class, 'demande_id');
    }

    public function typeConsultation(): BelongsTo
    {
        return $this->belongsTo(TypeConsultation::class);
    }
}
