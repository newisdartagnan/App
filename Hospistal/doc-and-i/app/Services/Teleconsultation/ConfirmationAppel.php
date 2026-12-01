<?php

namespace App\Services\Teleconsultation;

use App\Enums\MotifRemboursement;
use App\Enums\StatutConsultation;
use App\Enums\StatutPaiement;
use App\Enums\StatutRendezVous;
use App\Models\Consultation;
use App\Models\Paiement;
use App\Models\RendezVous;
use App\Models\User;
use App\Services\Paiement\PaiementRefuse;
use App\Services\Paiement\RemboursementService;
use App\Sms\EnvoyeurSms;
use App\Support\Montant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * « J'ai bien été appelé » : au téléphone, aucune machine ne prouve l'appel
 * que le médecin déclare. Après la consultation terminée, le patient le
 * confirme ou le conteste, une seule fois, dans le délai (72 h par défaut).
 *
 * Honoraires (PAY-09) : une consultation par téléphone terminée n'est
 * reversée au médecin que si l'appel est confirmé, ou si le délai est passé
 * sans réponse (le silence vaut accord), ou si la caisse a tranché une
 * contestation. Décision de la caisse, motivée et tracée : maintenir les
 * honoraires, ou demander le remboursement du patient (geste commercial,
 * validé par un second agent, PAY-07).
 */
final class ConfirmationAppel
{
    public const CONFIRME = 'confirme';

    public const CONTESTE = 'conteste';

    public const MAINTENIR = 'maintenir';

    public const REMBOURSER = 'rembourser';

    public function __construct(private readonly RemboursementService $remboursements) {}

    public static function delaiHeures(): int
    {
        return max(1, (int) config('doc-and-i.teleconsultation.confirmation_appel_heures', 72));
    }

    /** @throws AccesRefuse */
    public function repondre(User $patient, RendezVous $rdv, string $reponse): Consultation
    {
        if ($rdv->patient_id !== $patient->id || ! in_array($reponse, [self::CONFIRME, self::CONTESTE], true)) {
            throw new AccesRefuse('Réponse impossible.');
        }

        return DB::transaction(function () use ($rdv, $reponse) {
            $rdv = RendezVous::whereKey($rdv->id)->lockForUpdate()->firstOrFail();
            $consultation = Consultation::where('rendez_vous_id', $rdv->id)->lockForUpdate()->first();

            if (! $rdv->estParTelephone() || $rdv->statut !== StatutRendezVous::Termine
                || $consultation?->statut !== StatutConsultation::Terminee || $consultation->fin_le === null) {
                throw new AccesRefuse('Cette question ne concerne que les consultations par téléphone terminées.');
            }
            if ($consultation->appel_confirmation !== null) {
                throw new AccesRefuse('Vous avez déjà répondu pour cette consultation.');
            }
            if (CarbonImmutable::now() > self::limite($consultation)) {
                throw new AccesRefuse('Le délai pour répondre ('.self::delaiHeures().' heures après la consultation) est passé.');
            }

            $consultation->forceFill(['appel_confirmation' => $reponse, 'appel_confirmation_le' => CarbonImmutable::now()])->save();

            return $consultation;
        });
    }

    /** Ce que la page du rendez-vous montre au patient. */
    public static function pourLePatient(RendezVous $rdv): ?array
    {
        if (! $rdv->estParTelephone() || $rdv->statut !== StatutRendezVous::Termine) {
            return null;
        }
        $consultation = Consultation::where('rendez_vous_id', $rdv->id)->first();
        if ($consultation?->statut !== StatutConsultation::Terminee || $consultation->fin_le === null) {
            return null;
        }

        return [
            'question' => $consultation->appel_confirmation === null && CarbonImmutable::now() <= self::limite($consultation),
            'reponse' => match ($consultation->appel_confirmation) {
                self::CONFIRME => 'Vous avez confirmé avoir été appelé.',
                self::CONTESTE => match ($consultation->contestation_decision) {
                    self::REMBOURSER => 'Vous avez signalé ne pas avoir été appelé : après vérification, vous allez être remboursé.',
                    self::MAINTENIR => 'Vous avez signalé ne pas avoir été appelé : après vérification, l\'appel du médecin a été confirmé.',
                    default => 'Vous avez signalé ne pas avoir été appelé : la caisse vérifie et vous tiendra informé.',
                },
                default => null,
            },
        ];
    }

    /** Ce que l'agenda montre au médecin pour une consultation par téléphone terminée ; null sinon. */
    public static function pourLeMedecin(RendezVous $rdv, ?Consultation $consultation): ?string
    {
        if (! $rdv->estParTelephone() || $consultation?->statut !== StatutConsultation::Terminee || $consultation->fin_le === null) {
            return null;
        }

        return match (true) {
            $consultation->appel_confirmation === self::CONFIRME => 'Appel confirmé par le patient',
            $consultation->appel_confirmation === self::CONTESTE => match ($consultation->contestation_decision) {
                self::MAINTENIR => 'Appel contesté, honoraires maintenus par la caisse',
                self::REMBOURSER => 'Appel contesté : patient remboursé, pas d\'honoraires',
                default => 'Appel contesté par le patient : honoraires en attente de la caisse',
            },
            CarbonImmutable::now() <= self::limite($consultation) => 'En attente de la confirmation du patient',
            default => null,
        };
    }

    /**
     * Restreint une requête de rendez-vous à ceux dont les honoraires peuvent
     * être reversés : la vidéo toujours ; le téléphone si confirmé, délai
     * écoulé sans réponse, ou contestation tranchée.
     */
    public static function honorairesReversables(Builder $rendezVous): Builder
    {
        $limite = CarbonImmutable::now()->subHours(self::delaiHeures());

        return $rendezVous->where(fn (Builder $q) => $q
            ->where('mode', '!=', 'telephone')
            ->orWhereDoesntHave('consultation')
            ->orWhereHas('consultation', fn (Builder $c) => $c
                ->where('appel_confirmation', self::CONFIRME)
                ->orWhere(fn (Builder $x) => $x->where('appel_confirmation', self::CONTESTE)->whereNotNull('contestation_decision'))
                ->orWhere(fn (Builder $x) => $x->whereNull('appel_confirmation')->where(fn (Builder $f) => $f
                    ->where('statut', '!=', StatutConsultation::Terminee->value)->orWhereNull('fin_le')->orWhere('fin_le', '<=', $limite))))
        );
    }

    /** Contestations ouvertes, pour la caisse. */
    public function contestationsATraiter(): array
    {
        return Consultation::with(['rendezVous.patient:id,nom,prenom', 'rendezVous.medecin.user:id,nom,prenom'])
            ->where('appel_confirmation', self::CONTESTE)->whereNull('contestation_decision')
            ->orderBy('appel_confirmation_le')->limit(200)->get()
            ->map(fn (Consultation $c) => [
                'rendezVous' => $c->rendez_vous_id,
                'patient' => trim($c->rendezVous->patient->prenom.' '.mb_strtoupper((string) $c->rendezVous->patient->nom)),
                'medecin' => trim('Dr '.$c->rendezVous->medecin->user->prenom.' '.mb_strtoupper((string) $c->rendezVous->medecin->user->nom)),
                'consultation' => $c->debut_le?->setTimezone('Africa/Kinshasa')->format('d/m/Y H:i'),
                'appelDeclareLe' => $c->debut_le?->setTimezone('Africa/Kinshasa')->format('H:i'),
                'termineeLe' => $c->fin_le?->setTimezone('Africa/Kinshasa')->format('H:i'),
                'contesteeLe' => $c->appel_confirmation_le->setTimezone('Africa/Kinshasa')->format('d/m/Y H:i'),
            ])->all();
    }

    /** @throws PaiementRefuse */
    public function trancher(User $agent, RendezVous $rdv, string $decision, string $motif): Consultation
    {
        $motif = trim($motif);

        $consultation = DB::transaction(function () use ($agent, $rdv, $decision, $motif) {
            $rdv = RendezVous::whereKey($rdv->id)->lockForUpdate()->firstOrFail();
            $consultation = Consultation::where('rendez_vous_id', $rdv->id)->lockForUpdate()->first();
            if ($consultation?->appel_confirmation !== self::CONTESTE) {
                throw new PaiementRefuse('Le patient n\'a pas contesté cet appel.');
            }
            if ($consultation->contestation_decision !== null) {
                throw new PaiementRefuse('Cette contestation a déjà été traitée.');
            }

            if ($decision === self::REMBOURSER) {
                $paiements = Paiement::where('rendez_vous_id', $rdv->id)->where('statut', StatutPaiement::Reussi->value)->orderBy('confirme_le')->get();
                $demandes = 0;
                foreach ($paiements as $paiement) {
                    if ($paiement->resteRemboursableEnCentimes() > 0) {
                        $this->remboursements->demander($paiement, Montant::depuisCentimes($paiement->resteRemboursableEnCentimes()),
                            MotifRemboursement::GesteCommercial, $agent, 'Appel contesté par le patient : '.$motif);
                        $demandes++;
                    }
                }
                if ($demandes === 0) {
                    throw new PaiementRefuse('Rien à rembourser : le paiement a déjà été rendu.');
                }
            }

            $consultation->forceFill([
                'contestation_decision' => $decision,
                'contestation_motif' => $motif,
                'contestation_traitee_par' => $agent->id,
                'contestation_traitee_le' => CarbonImmutable::now(),
            ])->save();

            return $consultation;
        });

        $this->prevenirPatient($rdv->fresh('patient'), $decision);

        return $consultation;
    }

    /** NOT-02 : SMS sans donnée de santé ; une panne SMS ne défait pas la décision (journal sans numéro). */
    private function prevenirPatient(RendezVous $rdv, string $decision): void
    {
        $texte = $decision === self::REMBOURSER
            ? 'MEDIHOME : apres verification, votre consultation va etre remboursee. Un SMS vous previendra de l\'envoi.'
            : 'MEDIHOME : apres verification, l\'appel du medecin est confirme. Pour toute question, contactez MEDIHOME.';
        try {
            app(EnvoyeurSms::class)->envoyer($rdv->patient->telephone, $texte);
        } catch (Throwable $erreur) {
            Log::warning('SMS de décision sur un appel contesté non envoyé', ['rendez_vous' => $rdv->id, 'erreur' => $erreur::class]);
        }
    }

    private static function limite(Consultation $consultation): CarbonImmutable
    {
        return $consultation->fin_le->addHours(self::delaiHeures());
    }
}
