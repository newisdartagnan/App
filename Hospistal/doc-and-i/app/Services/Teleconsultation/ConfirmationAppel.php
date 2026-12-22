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
 * « J'ai bien été appelé », « le médecin est bien venu » : au téléphone et à
 * domicile, aucune machine ne prouve ce que le médecin déclare (l'appel,
 * son arrivée, l'absence du patient). Après la consultation terminée, ou
 * l'absence du patient notée par le médecin, le patient confirme ou
 * conteste, une seule fois, dans le délai (72 h par défaut).
 *
 * Honoraires (PAY-09) : une telle consultation n'est reversée au médecin que
 * si le patient a confirmé, ou si le délai est passé sans réponse (le
 * silence vaut accord), ou si la caisse a tranché une contestation.
 * Décision de la caisse, motivée et tracée : maintenir les honoraires, ou
 * demander le remboursement du patient (geste commercial, validé par un
 * second agent, PAY-07).
 *
 * Les colonnes gardent leur nom d'origine (appel_confirmation…) : à domicile,
 * elles portent la venue du médecin.
 */
final class ConfirmationAppel
{
    public const CONFIRME = 'confirme';

    public const CONTESTE = 'conteste';

    public const MAINTENIR = 'maintenir';

    public const REMBOURSER = 'rembourser';

    /** Ce que le patient confirme ou conteste. */
    private const APPEL = 'appel';

    private const VENUE = 'venue';

    private const ABSENCE = 'absence';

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

            if (self::objet($rdv, $consultation) === null) {
                throw new AccesRefuse('Cette question ne concerne que les consultations par téléphone ou à domicile, terminées ou manquées.');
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

    /** Ce que la page du rendez-vous montre au patient : la question (titre, boutons) ou sa réponse ; null sinon. */
    public static function pourLePatient(RendezVous $rdv): ?array
    {
        $consultation = $rdv->sansAppelVideo() ? Consultation::where('rendez_vous_id', $rdv->id)->first() : null;
        $objet = self::objet($rdv, $consultation);
        if ($objet === null) {
            return null;
        }

        [$titre, $oui, $non, $avertissement] = match ($objet) {
            self::APPEL => ['Le médecin vous a-t-il bien appelé ?', 'Oui, j\'ai bien été appelé', 'Non, je n\'ai pas été appelé',
                'Le médecin ne vous a pas appelé ? La caisse va vérifier ; vous pourrez être remboursé.'],
            self::VENUE => ['Le médecin est-il bien venu chez vous ?', 'Oui, il est bien venu', 'Non, il n\'est pas venu',
                'Le médecin n\'est pas venu ? La caisse va vérifier ; vous pourrez être remboursé.'],
            default => $rdv->estADomicile()
                ? ['Le médecin a noté que vous n\'étiez pas là. Est-ce exact ?', 'Oui, c\'est exact', 'Non, j\'étais là',
                    'Vous étiez là et le médecin n\'est pas venu ? La caisse va vérifier ; vous pourrez être remboursé.']
                : ['Le médecin a noté que vous n\'avez pas répondu à son appel. Est-ce exact ?', 'Oui, c\'est exact', 'Non, il ne m\'a pas appelé',
                    'Le médecin ne vous a pas appelé ? La caisse va vérifier ; vous pourrez être remboursé.'],
        };

        return [
            'question' => $consultation->appel_confirmation === null && CarbonImmutable::now() <= self::limite($consultation),
            'titre' => $titre,
            'oui' => $oui,
            'non' => $non,
            'avertissement' => $avertissement,
            'reponse' => self::reponsePatient($objet, $consultation),
        ];
    }

    /** Message affiché au patient juste après sa réponse. */
    public static function merci(RendezVous $rdv, string $reponse): string
    {
        $objet = self::objet($rdv, Consultation::where('rendez_vous_id', $rdv->id)->first());

        return match (true) {
            $reponse === self::CONTESTE => 'Merci de nous avoir prévenus. La caisse vérifie et vous tiendra informé ; vous pourrez être remboursé.',
            $objet === self::VENUE => 'Merci : nous avons noté que le médecin est bien venu.',
            $objet === self::ABSENCE => 'Merci pour votre réponse.',
            default => 'Merci : nous avons noté que le médecin vous a bien appelé.',
        };
    }

    /** Ce que l'agenda montre au médecin pour une consultation terminée au téléphone ou à domicile ; null sinon. */
    public static function pourLeMedecin(RendezVous $rdv, ?Consultation $consultation): ?string
    {
        $objet = self::objet($rdv, $consultation);
        if ($objet === null || $objet === self::ABSENCE) {
            return null;
        }
        $quoi = $objet === self::VENUE ? 'Venue' : 'Appel';

        return match (true) {
            $consultation->appel_confirmation === self::CONFIRME => $quoi.($objet === self::VENUE ? ' confirmée' : ' confirmé').' par le patient',
            $consultation->appel_confirmation === self::CONTESTE => match ($consultation->contestation_decision) {
                self::MAINTENIR => $quoi.($objet === self::VENUE ? ' contestée' : ' contesté').', honoraires maintenus par la caisse',
                self::REMBOURSER => $quoi.($objet === self::VENUE ? ' contestée' : ' contesté').' : patient remboursé, pas d\'honoraires',
                default => $quoi.($objet === self::VENUE ? ' contestée' : ' contesté').' par le patient : honoraires en attente de la caisse',
            },
            CarbonImmutable::now() <= self::limite($consultation) => 'En attente de la confirmation du patient',
            default => null,
        };
    }

    /**
     * Restreint une requête de rendez-vous à ceux dont les honoraires peuvent
     * être reversés : la vidéo toujours ; le téléphone et le domicile si le
     * patient a confirmé, délai écoulé sans réponse, ou contestation
     * tranchée (consultation terminée ou absence du patient notée).
     */
    public static function honorairesReversables(Builder $rendezVous): Builder
    {
        $limite = CarbonImmutable::now()->subHours(self::delaiHeures());
        $aConfirmer = [StatutConsultation::Terminee->value, StatutConsultation::PatientAbsent->value];

        return $rendezVous->where(fn (Builder $q) => $q
            ->whereNotIn('mode', ['telephone', 'domicile'])
            ->orWhereDoesntHave('consultation')
            ->orWhereHas('consultation', fn (Builder $c) => $c
                ->where('appel_confirmation', self::CONFIRME)
                ->orWhere(fn (Builder $x) => $x->where('appel_confirmation', self::CONTESTE)->whereNotNull('contestation_decision'))
                ->orWhere(fn (Builder $x) => $x->whereNull('appel_confirmation')->where(fn (Builder $f) => $f
                    ->whereNotIn('statut', $aConfirmer)->orWhereNull('fin_le')->orWhere('fin_le', '<=', $limite))))
        );
    }

    /** Contestations ouvertes, pour la caisse. */
    public function contestationsATraiter(): array
    {
        return Consultation::with(['rendezVous.patient:id,nom,prenom', 'rendezVous.medecin.user:id,nom,prenom'])
            ->where('appel_confirmation', self::CONTESTE)->whereNull('contestation_decision')
            ->orderBy('appel_confirmation_le')->limit(200)->get()
            ->map(function (Consultation $c) {
                $rdv = $c->rendezVous;
                $objet = self::objet($rdv, $c);

                return [
                    'rendezVous' => $c->rendez_vous_id,
                    'patient' => trim($rdv->patient->prenom.' '.mb_strtoupper((string) $rdv->patient->nom)),
                    'medecin' => trim('Dr '.$rdv->medecin->user->prenom.' '.mb_strtoupper((string) $rdv->medecin->user->nom)),
                    'mode' => $rdv->mode->libelle(),
                    'conteste' => match ($objet) {
                        self::VENUE => 'La venue du médecin',
                        self::ABSENCE => 'L\'absence du patient',
                        default => 'L\'appel du médecin',
                    },
                    'rendezVousLe' => $rdv->debut->setTimezone('Africa/Kinshasa')->format('d/m/Y H:i'),
                    // Heure de ce que le médecin a déclaré : début (appel, arrivée) ou absence du patient.
                    'declareLe' => ($objet === self::ABSENCE ? $c->fin_le : $c->debut_le)?->setTimezone('Africa/Kinshasa')->format('H:i'),
                    'termineeLe' => $objet === self::ABSENCE ? null : $c->fin_le?->setTimezone('Africa/Kinshasa')->format('H:i'),
                    // Noms d'origine, gardés pour l'écran existant.
                    'consultation' => $c->debut_le?->setTimezone('Africa/Kinshasa')->format('d/m/Y H:i'),
                    'appelDeclareLe' => $c->debut_le?->setTimezone('Africa/Kinshasa')->format('H:i'),
                    'contesteeLe' => $c->appel_confirmation_le->setTimezone('Africa/Kinshasa')->format('d/m/Y H:i'),
                ];
            })->all();
    }

    /** @throws PaiementRefuse */
    public function trancher(User $agent, RendezVous $rdv, string $decision, string $motif): Consultation
    {
        $motif = trim($motif);

        $consultation = DB::transaction(function () use ($agent, $rdv, $decision, $motif) {
            $rdv = RendezVous::whereKey($rdv->id)->lockForUpdate()->firstOrFail();
            $consultation = Consultation::where('rendez_vous_id', $rdv->id)->lockForUpdate()->first();
            if ($consultation?->appel_confirmation !== self::CONTESTE) {
                throw new PaiementRefuse('Le patient n\'a rien contesté pour ce rendez-vous.');
            }
            if ($consultation->contestation_decision !== null) {
                throw new PaiementRefuse('Cette contestation a déjà été traitée.');
            }

            if ($decision === self::REMBOURSER) {
                $paiements = Paiement::where('rendez_vous_id', $rdv->id)->where('statut', StatutPaiement::Reussi->value)->orderBy('confirme_le')->get();
                $demandes = 0;
                $justification = match (self::objet($rdv, $consultation)) {
                    self::VENUE => 'Venue contestée par le patient : ',
                    self::ABSENCE => 'Absence contestée par le patient : ',
                    default => 'Appel contesté par le patient : ',
                };
                foreach ($paiements as $paiement) {
                    if ($paiement->resteRemboursableEnCentimes() > 0) {
                        $this->remboursements->demander($paiement, Montant::depuisCentimes($paiement->resteRemboursableEnCentimes()),
                            MotifRemboursement::GesteCommercial, $agent, $justification.$motif);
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

        $this->prevenirPatient($rdv->fresh('patient'), $decision, $consultation);

        return $consultation;
    }

    /** NOT-02 : SMS sans donnée de santé ; une panne SMS ne défait pas la décision (journal sans numéro). */
    private function prevenirPatient(RendezVous $rdv, string $decision, Consultation $consultation): void
    {
        $texte = match (true) {
            $decision === self::REMBOURSER => 'MEDIHOME : apres verification, votre consultation va etre remboursee. Un SMS vous previendra de l\'envoi.',
            self::objet($rdv, $consultation) === self::VENUE => 'MEDIHOME : apres verification, la venue du medecin est confirmee. Pour toute question, contactez MEDIHOME.',
            self::objet($rdv, $consultation) === self::ABSENCE => 'MEDIHOME : apres verification, votre absence au rendez-vous est confirmee. Pour toute question, contactez MEDIHOME.',
            default => 'MEDIHOME : apres verification, l\'appel du medecin est confirme. Pour toute question, contactez MEDIHOME.',
        };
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

    /**
     * Ce que le patient peut confirmer ou contester pour ce rendez-vous : l'appel
     * ou la venue (consultation terminée), l'absence notée par le médecin ; null
     * en vidéo, ou pour toute autre issue.
     */
    private static function objet(RendezVous $rdv, ?Consultation $consultation): ?string
    {
        if (! $rdv->sansAppelVideo() || $consultation === null || $consultation->fin_le === null) {
            return null;
        }

        return match (true) {
            $rdv->statut === StatutRendezVous::Termine && $consultation->statut === StatutConsultation::Terminee => $rdv->estADomicile() ? self::VENUE : self::APPEL,
            $rdv->statut === StatutRendezVous::AbsencePatient && $consultation->statut === StatutConsultation::PatientAbsent => self::ABSENCE,
            default => null,
        };
    }

    /** Ce que le patient lit une fois qu'il a répondu (et la décision de la caisse) ; null tant qu'il n'a pas répondu. */
    private static function reponsePatient(string $objet, Consultation $consultation): ?string
    {
        if ($consultation->appel_confirmation === self::CONFIRME) {
            return match ($objet) {
                self::VENUE => 'Vous avez confirmé la venue du médecin.',
                self::ABSENCE => 'Vous avez confirmé votre absence.',
                default => 'Vous avez confirmé avoir été appelé.',
            };
        }
        if ($consultation->appel_confirmation !== self::CONTESTE) {
            return null;
        }

        $signale = match ($objet) {
            self::VENUE => 'Vous avez signalé que le médecin n\'est pas venu',
            self::ABSENCE => 'Vous avez signalé que vous étiez là',
            default => 'Vous avez signalé ne pas avoir été appelé',
        };

        return $signale.match ($consultation->contestation_decision) {
            self::REMBOURSER => ' : après vérification, vous allez être remboursé.',
            self::MAINTENIR => match ($objet) {
                self::VENUE => ' : après vérification, sa venue a été confirmée.',
                self::ABSENCE => ' : après vérification, votre absence a été confirmée.',
                default => ' : après vérification, l\'appel du médecin a été confirmé.',
            },
            default => ' : la caisse vérifie et vous tiendra informé.',
        };
    }
}
