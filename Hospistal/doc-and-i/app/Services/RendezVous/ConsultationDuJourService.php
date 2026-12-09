<?php

namespace App\Services\RendezVous;

use App\Enums\ModeConsultation;
use App\Enums\StatutRendezVous;
use App\Models\DemandeConsultation;
use App\Models\DemandeDuJour;
use App\Models\Medecin;
use App\Models\RendezVous;
use App\Models\TypeConsultation;
use App\Sms\EnvoyeurSms;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Consultation du jour, non programmée (demande à la volée).
 *
 * Le patient qui doit consulter aujourd'hui (certificat pour un voyage, un
 * visa…) demande une consultation en vidéo ou au téléphone, à commencer au
 * plus tard dans 1, 2 ou 4 heures. Les médecins de garde de la spécialité
 * reçoivent un SMS ; tout médecin réservable de la spécialité voit la demande
 * dans son espace, sans l'identité ni le motif du patient. Le premier qui
 * accepte fixe l'heure, hors de ses plages mais pas sur un rendez-vous ou une
 * absence : un rendez-vous en attente de paiement naît, au prix du type
 * (RG-13), et le patient paie comme pour tout rendez-vous (RG-01). Si
 * personne n'accepte à temps, la demande expire : le patient n'a rien payé et
 * peut choisir un créneau.
 *
 * Verrous, dans cet ordre : agenda du médecin (verrou consultatif), demande
 * du jour, demande de consultation, rendez-vous. Les SMS partent après la
 * validation de la transaction, jamais pour une opération annulée.
 *
 * NOT-02 : aucun SMS ne contient de donnée médicale (ni motif, ni type, ni
 * nom de médecin ou de patient) : seulement des heures.
 */
class ConsultationDuJourService
{
    private const INDEX_EN_ATTENTE = 'demandes_du_jour_une_en_attente_par_patient';

    private const INDEX_ATTENTE_PATIENT = 'rendez_vous_une_attente_par_patient';

    private const INDEX_CRENEAU = 'rendez_vous_un_occupant_par_creneau';

    public function __construct(
        private readonly CreneauxService $creneaux,
        private readonly ReservationService $reservations,
        private readonly EnvoyeurSms $sms,
    ) {}

    // --- Réglages ---------------------------------------------------------

    /** @return list<int> délais proposés au patient, en minutes */
    public static function delais(): array
    {
        return array_values(array_map('intval', (array) config('doc-and-i.consultation_du_jour.delais_minutes')));
    }

    /** @return list<int> durées de garde proposées au médecin, en heures */
    public static function gardes(): array
    {
        return array_values(array_map('intval', (array) config('doc-and-i.consultation_du_jour.gardes_heures')));
    }

    public static function pas(): int
    {
        return max(1, (int) config('doc-and-i.consultation_du_jour.pas_minutes'));
    }

    public static function debutMinimum(): int
    {
        return max(0, (int) config('doc-and-i.consultation_du_jour.debut_minimum_minutes'));
    }

    /** « Dans l'heure », « Dans les 2 heures »… */
    public static function libelleDelai(int $minutes): string
    {
        return match (true) {
            $minutes === 60 => 'Dans l\'heure',
            $minutes % 60 === 0 => 'Dans les '.intdiv($minutes, 60).' heures',
            default => "Dans les {$minutes} minutes",
        };
    }

    /** Heure limite d'une demande faite maintenant avec ce délai, arrondie au pas inférieur. */
    public static function auPlusTard(int $delaiMinutes, ?DateTimeInterface $maintenant = null): CarbonImmutable
    {
        return self::surLaGrille(CreneauxService::local($maintenant ?? CarbonImmutable::now())->addMinutes($delaiMinutes), false);
    }

    /** Premier début qu'un médecin peut fixer maintenant : le temps de payer, arrondi au pas supérieur. */
    public static function premierDebut(?DateTimeInterface $maintenant = null): CarbonImmutable
    {
        return self::surLaGrille(CreneauxService::local($maintenant ?? CarbonImmutable::now())->addMinutes(self::debutMinimum()), true);
    }

    /** En attente, mais plus aucun début possible avant l'heure limite du patient. */
    public static function estEchue(DemandeDuJour $demande, ?DateTimeInterface $maintenant = null): bool
    {
        return $demande->statut === DemandeDuJour::EN_ATTENTE && self::premierDebut($maintenant) > $demande->au_plus_tard;
    }

    /** Médecins réservables de la spécialité, de garde maintenant. */
    public function medecinsDeGarde(string $specialiteId): Builder
    {
        return Medecin::reservables()->deGarde()->where('specialite_id', $specialiteId);
    }

    // --- Patient ----------------------------------------------------------

    /**
     * Envoie la demande : une seule en attente par patient, quelques-unes par
     * jour, pas pendant qu'un autre créneau attend son paiement, et seulement
     * si un médecin est de garde. La demande de consultation attend alors un
     * médecin et ne se réserve pas en même temps.
     *
     * @throws ReservationRefusee
     */
    public function creer(DemandeConsultation $demande, TypeConsultation $type, ModeConsultation $mode, int $delaiMinutes): DemandeDuJour
    {
        if (! in_array($mode, [ModeConsultation::Video, ModeConsultation::Telephone], true)) {
            throw new ReservationRefusee('Une consultation du jour se fait en vidéo ou par téléphone.');
        }
        if (! in_array($delaiMinutes, self::delais(), true)) {
            throw new ReservationRefusee('Choisissez un des délais proposés.');
        }

        $demandeDuJour = $this->traduireViolations(fn () => DB::transaction(function () use ($demande, $type, $mode, $delaiMinutes) {
            $demande = DemandeConsultation::whereKey($demande->id)->lockForUpdate()->firstOrFail();
            if ($demande->statut !== 'ouverte') {
                throw new ReservationRefusee($demande->statut === 'orientee_urgence'
                    ? 'Vos réponses signalent une urgence : rendez-vous tout de suite dans un service d\'urgence.'
                    : 'Cette demande ne peut plus être envoyée. Retrouvez-la dans « Mes rendez-vous ».');
            }

            $type = TypeConsultation::findOrFail($type->id);
            $this->creneaux->verifierType($type);

            $patientId = $demande->patient_id;
            $this->expirerEchues($patientId);
            $this->reservations->expirerAttentesEchues(null, $patientId);

            if (DemandeDuJour::where('patient_id', $patientId)->where('statut', DemandeDuJour::EN_ATTENTE)->exists()) {
                throw new ReservationRefusee('Vous avez déjà une demande du jour en cours. Attendez la réponse d\'un médecin ou annulez-la.');
            }
            if (RendezVous::where('patient_id', $patientId)->where('statut', StatutRendezVous::EnAttentePaiement->value)->exists()) {
                throw new ReservationRefusee('Vous avez un créneau en attente de paiement : payez-le ou annulez-le d\'abord.');
            }

            $maintenant = CarbonImmutable::now(config('app.timezone'));
            $max = (int) config('doc-and-i.consultation_du_jour.demandes_max_par_jour');
            if (DemandeDuJour::where('patient_id', $patientId)->where('created_at', '>=', $maintenant->startOfDay())->count() >= $max) {
                throw new ReservationRefusee("Vous avez déjà fait {$max} demandes du jour aujourd'hui. Choisissez plutôt un créneau.");
            }
            if (! $this->medecinsDeGarde($type->specialite_id)->exists()) {
                throw new ReservationRefusee('Aucun médecin n\'est de garde en ce moment pour cette consultation. Choisissez plutôt un créneau.');
            }

            $nouvelle = new DemandeDuJour;
            $nouvelle->forceFill([
                'demande_id' => $demande->id,
                'patient_id' => $patientId,
                'type_consultation_id' => $type->id,
                'specialite_id' => $type->specialite_id,
                'mode' => $mode,
                'au_plus_tard' => self::auPlusTard($delaiMinutes, $maintenant),
                'statut' => DemandeDuJour::EN_ATTENTE,
            ])->save();

            $demande->specialite_id = $type->specialite_id;
            $demande->statut = 'en_attente_medecin';
            $demande->save();

            return $nouvelle;
        }));

        $this->prevenirMedecinsDeGarde($demandeDuJour);

        return $demandeDuJour->refresh();
    }

    /**
     * Le patient annule sa demande tant qu'aucun médecin n'a accepté ; la
     * demande de consultation redevient ouverte (choix d'un créneau). Une
     * demande déjà close reste close : sans effet (double envoi).
     *
     * @throws ReservationRefusee
     */
    public function annuler(DemandeDuJour $demandeDuJour): DemandeDuJour
    {
        return DB::transaction(function () use ($demandeDuJour) {
            $demandeDuJour = DemandeDuJour::whereKey($demandeDuJour->id)->lockForUpdate()->firstOrFail();

            if ($demandeDuJour->statut === DemandeDuJour::ACCEPTEE) {
                throw new ReservationRefusee('Un médecin a déjà accepté : annulez le rendez-vous depuis « Mes rendez-vous ».');
            }

            if ($demandeDuJour->statut === DemandeDuJour::EN_ATTENTE) {
                $this->clore($demandeDuJour, DemandeDuJour::ANNULEE);
            }

            return $demandeDuJour;
        });
    }

    /**
     * Expire les demandes en attente qu'aucun médecin ne peut plus accepter
     * à temps (toutes, ou celles d'un patient). Le patient est prévenu une
     * seule fois : la ligne est verrouillée et relue, une expiration déjà
     * faite n'est pas refaite.
     */
    public function expirerEchues(?string $patientId = null): int
    {
        return DB::transaction(function () use ($patientId) {
            $maintenant = CarbonImmutable::now(config('app.timezone'));

            $echues = DemandeDuJour::query()
                ->where('statut', DemandeDuJour::EN_ATTENTE)
                // Large d'un pas, puis la règle exacte : estEchue().
                ->where('au_plus_tard', '<', $maintenant->addMinutes(self::debutMinimum() + self::pas()))
                ->when($patientId, fn ($q) => $q->where('patient_id', $patientId))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->filter(fn (DemandeDuJour $d) => self::estEchue($d, $maintenant));

            foreach ($echues as $demandeDuJour) {
                $this->clore($demandeDuJour, DemandeDuJour::EXPIREE);
                $patient = $demandeDuJour->patient()->first(['id', 'telephone']);
                DB::afterCommit(fn () => $this->envoyer($patient?->telephone,
                    'MEDIHOME : aucun medecin n\'a pu accepter votre demande a temps. Vous n\'avez rien paye : vous pouvez choisir un creneau dans l\'application.',
                    ['demande_du_jour' => $demandeDuJour->id]));
            }

            return $echues->count();
        });
    }

    // --- Médecin ----------------------------------------------------------

    /**
     * Heures que ce médecin peut proposer : du premier début possible (le
     * temps de payer) à l'heure limite du patient, toutes les pas_minutes,
     * hors rendez-vous et absences.
     *
     * @return list<CarbonImmutable>
     */
    public function heuresProposees(DemandeDuJour $demandeDuJour, Medecin $medecin, ?TypeConsultation $type = null): array
    {
        if ($demandeDuJour->statut !== DemandeDuJour::EN_ATTENTE) {
            return [];
        }

        $type ??= TypeConsultation::findOrFail($demandeDuJour->type_consultation_id);

        return $this->creneaux->heuresLibres($medecin, self::premierDebut(), $demandeDuJour->au_plus_tard, (int) $type->duree_minutes, self::pas());
    }

    /**
     * Le premier médecin qui accepte fixe l'heure : rendez-vous en attente de
     * paiement (délai ordinaire, jamais au-delà du début), au prix du type.
     * Le patient est prévenu par SMS.
     *
     * @throws ReservationRefusee
     */
    public function accepter(DemandeDuJour $demandeDuJour, Medecin $medecin, DateTimeInterface $debut): RendezVous
    {
        $debut = CreneauxService::local($debut);

        $rdv = $this->traduireViolations(fn () => DB::transaction(function () use ($demandeDuJour, $medecin, $debut) {
            $this->reservations->verrouillerAgenda($medecin->id);
            $demandeDuJour = DemandeDuJour::whereKey($demandeDuJour->id)->lockForUpdate()->firstOrFail();
            $medecin = Medecin::findOrFail($medecin->id);

            $this->verifierMedecin($medecin, 'vous ne pouvez pas accepter de consultation');
            if ($demandeDuJour->specialite_id !== $medecin->specialite_id) {
                throw new ReservationRefusee('Cette demande relève d\'une autre spécialité.');
            }

            match ($demandeDuJour->statut) {
                DemandeDuJour::EN_ATTENTE => null,
                DemandeDuJour::ACCEPTEE => throw new ReservationRefusee($demandeDuJour->medecin_id === $medecin->id
                    ? 'Vous avez déjà accepté cette demande : consultation à '.$this->heureDuRendezVous($demandeDuJour).'.'
                    : 'Un autre médecin a déjà accepté cette demande.'),
                DemandeDuJour::ANNULEE => throw new ReservationRefusee('Le patient a annulé cette demande.'),
                default => throw new ReservationRefusee('Cette demande a expiré : le patient n\'a pas trouvé de médecin à temps.'),
            };
            if (self::estEchue($demandeDuJour)) {
                throw new ReservationRefusee('Cette demande a expiré : le patient n\'a pas trouvé de médecin à temps.');
            }

            $type = TypeConsultation::findOrFail($demandeDuJour->type_consultation_id);
            try {
                $this->creneaux->verifierType($type);
            } catch (ReservationRefusee) {
                throw new ReservationRefusee('Ce type de consultation n\'est plus proposé : la demande ne peut pas être acceptée.');
            }

            $demande = DemandeConsultation::whereKey($demandeDuJour->demande_id)->lockForUpdate()->firstOrFail();
            if ($demande->statut !== 'en_attente_medecin') {
                throw new ReservationRefusee('Cette demande n\'attend plus de médecin.');
            }

            $this->reservations->expirerAttentesEchues($medecin->id, $demandeDuJour->patient_id);

            $proposee = false;
            foreach ($this->heuresProposees($demandeDuJour, $medecin, $type) as $heure) {
                $proposee = $proposee || $heure->getTimestamp() === $debut->getTimestamp();
            }
            if (! $proposee) {
                throw new ReservationRefusee('Choisissez une des heures proposées.');
            }

            $maintenant = CarbonImmutable::now(config('app.timezone'));
            $limitePaiement = $maintenant->addMinutes((int) config('doc-and-i.rendez_vous.delai_paiement_minutes'));

            $rdv = new RendezVous;
            $rdv->forceFill([
                'demande_id' => $demande->id,
                'demande_du_jour_id' => $demandeDuJour->id,
                'patient_id' => $demandeDuJour->patient_id,
                'medecin_id' => $medecin->id,
                'type_consultation_id' => $type->id,
                'debut' => $debut,
                'fin' => $debut->addMinutes($type->duree_minutes),
                'statut' => StatutRendezVous::EnAttentePaiement,
                'expire_le' => $limitePaiement < $debut ? $limitePaiement : $debut,
                // Même prix qu'un rendez-vous de ce type (pas de supplément : décision du client).
                'prix' => $type->prix,
                'devise' => $type->devise,
                'mode' => $demandeDuJour->mode,
            ])->save();

            $demandeDuJour->forceFill([
                'statut' => DemandeDuJour::ACCEPTEE,
                'medecin_id' => $medecin->id,
                'rendez_vous_id' => $rdv->id,
                'accepte_le' => $maintenant,
            ])->save();

            $demande->statut = 'reservee';
            $demande->save();

            $patient = $demandeDuJour->patient()->first(['id', 'telephone']);
            $heure = $debut->format('H:i');
            $avant = CreneauxService::local($rdv->expire_le)->format('H:i');
            DB::afterCommit(fn () => $this->envoyer($patient?->telephone,
                "MEDIHOME : un medecin peut vous recevoir aujourd'hui a {$heure}. Payez avant {$avant} dans l'application pour confirmer.",
                ['rendez_vous' => $rdv->id]));

            return $rdv;
        }));

        return $rdv;
    }

    /**
     * Le médecin prend sa garde pour quelques heures : il reçoit un SMS à
     * chaque nouvelle demande de sa spécialité. Une nouvelle garde remplace
     * la précédente.
     *
     * @throws ReservationRefusee
     */
    public function prendreGarde(Medecin $medecin, int $heures): Medecin
    {
        if (! in_array($heures, self::gardes(), true)) {
            throw new ReservationRefusee('Choisissez une des durées proposées.');
        }
        $this->verifierMedecin($medecin, 'la garde n\'est pas possible');

        $medecin->forceFill(['garde_jusqu_a' => CarbonImmutable::now(config('app.timezone'))->addHours($heures)])->save();

        return $medecin;
    }

    public function arreterGarde(Medecin $medecin): Medecin
    {
        $medecin->forceFill(['garde_jusqu_a' => null])->save();

        return $medecin;
    }

    /**
     * Paiement encaissé d'une consultation du jour (lot paiement), dans la
     * transaction du rappel : le médecin est prévenu par SMS après validation.
     */
    public function prevenirMedecinDuPaiement(RendezVous $rdv): void
    {
        if (! $rdv->estDuJour()) {
            return;
        }

        $telephone = Medecin::with('user:id,telephone')->find($rdv->medecin_id)?->user?->telephone;
        $heure = CreneauxService::local($rdv->debut)->format('H:i');

        DB::afterCommit(fn () => $this->envoyer($telephone,
            "MEDIHOME : la consultation du jour de {$heure} est payee, elle est confirmee.",
            ['rendez_vous' => $rdv->id]));
    }

    // --- Interne ----------------------------------------------------------

    /** SMS aux médecins de garde de la spécialité (au plus medecins_alertes_max). */
    private function prevenirMedecinsDeGarde(DemandeDuJour $demandeDuJour): void
    {
        $medecins = $this->medecinsDeGarde($demandeDuJour->specialite_id)
            ->with('user:id,telephone')
            ->orderByDesc('garde_jusqu_a')
            ->orderBy('id')
            ->limit(max(0, (int) config('doc-and-i.consultation_du_jour.medecins_alertes_max')))
            ->get();

        $heure = CreneauxService::local($demandeDuJour->au_plus_tard)->format('H:i');
        $texte = "MEDIHOME : nouvelle demande de consultation du jour, a commencer au plus tard a {$heure}. Ouvrez votre espace medecin pour l'accepter.";

        $prevenus = 0;
        foreach ($medecins as $medecin) {
            if ($this->envoyer($medecin->user?->telephone, $texte, ['demande_du_jour' => $demandeDuJour->id, 'medecin' => $medecin->id])) {
                $prevenus++;
            }
        }

        DemandeDuJour::whereKey($demandeDuJour->id)->update(['medecins_alertes' => $prevenus]);
    }

    /** Clôt une demande en attente (expirée, annulée) ; la demande de consultation redevient ouverte. */
    private function clore(DemandeDuJour $demandeDuJour, string $statut): void
    {
        $demandeDuJour->forceFill(['statut' => $statut, 'close_le' => CarbonImmutable::now()])->save();

        DemandeConsultation::whereKey($demandeDuJour->demande_id)
            ->where('statut', 'en_attente_medecin')
            ->update(['statut' => 'ouverte']);
    }

    /** @throws ReservationRefusee */
    private function verifierMedecin(Medecin $medecin, string $consequence): void
    {
        if ($medecin->ordre_verifie_le === null) {
            throw new ReservationRefusee("Vous n'êtes pas encore proposé aux patients : {$consequence}.");
        }
        if (! $medecin->actif) {
            throw new ReservationRefusee("Votre profil est désactivé : {$consequence}.");
        }
    }

    private function heureDuRendezVous(DemandeDuJour $demandeDuJour): string
    {
        $debut = RendezVous::whereKey($demandeDuJour->rendez_vous_id)->value('debut');

        return $debut ? CreneauxService::local($debut)->format('H:i') : '?';
    }

    /**
     * SMS sans donnée médicale. Un échec chez l'opérateur ne défait rien :
     * la demande est visible dans les espaces. Seulement la classe de
     * l'erreur dans le journal : le message d'un pilote SMS peut contenir le
     * numéro du destinataire.
     */
    private function envoyer(?string $telephone, string $texte, array $contexte): bool
    {
        if (! $telephone) {
            return false;
        }

        try {
            $this->sms->envoyer($telephone, $texte);

            return true;
        } catch (Throwable $e) {
            Log::warning('SMS de consultation du jour non envoyé.', $contexte + ['erreur' => $e::class]);

            return false;
        }
    }

    /** Heure sur la grille des pas_minutes depuis minuit (Kinshasa, sans changement d'heure). */
    private static function surLaGrille(CarbonImmutable $instant, bool $versLeHaut): CarbonImmutable
    {
        $pas = self::pas() * 60;
        $minuit = $instant->startOfDay();
        $secondes = $instant->getTimestamp() - $minuit->getTimestamp();
        $arrondi = $versLeHaut ? (int) ceil($secondes / $pas) * $pas : intdiv($secondes, $pas) * $pas;

        return $minuit->addSeconds($arrondi);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    private function traduireViolations(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (UniqueConstraintViolationException $e) {
            throw match (true) {
                str_contains($e->getMessage(), self::INDEX_EN_ATTENTE) => new ReservationRefusee(
                    'Vous avez déjà une demande du jour en cours. Attendez la réponse d\'un médecin ou annulez-la.', 0, $e),
                str_contains($e->getMessage(), self::INDEX_ATTENTE_PATIENT) => new ReservationRefusee(
                    'Le patient règle en ce moment un autre rendez-vous : réessayez dans quelques minutes.', 0, $e),
                str_contains($e->getMessage(), self::INDEX_CRENEAU) => new ReservationRefusee(
                    'Cette heure vient d\'être prise dans votre agenda : choisissez-en une autre.', 0, $e),
                default => $e,
            };
        }
    }
}
