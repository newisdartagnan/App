<?php

namespace App\Services\RendezVous;

use App\Enums\ModeConsultation;
use App\Enums\StatutRendezVous;
use App\Models\Medecin;
use App\Models\RendezVous;
use App\Models\Specialite;
use App\Models\TypeConsultation;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * RDV-04 : créneaux libres d'un médecin pour un type de consultation.
 *
 * Les plages sont hebdomadaires, en heure de Kinshasa (fuseau de
 * l'application, UTC+1 toute l'année, sans changement d'heure). Un créneau
 * dure le temps du type ; il est retiré s'il touche une absence ou un
 * rendez-vous occupant (confirmé, ou en attente de paiement non échue), quelle
 * que soit la durée de ce dernier, s'il est passé, ou s'il commence dans moins
 * de delai_minimum_minutes. Tout est calculé à partir de now() : les tests
 * fixent l'heure avec travelTo().
 *
 * Visites à domicile : seulement chez un médecin qui se déplace ; entre une
 * visite et toute autre consultation du médecin, le temps de trajet
 * (domicile.trajet_minutes) reste libre, avant comme après. Entre deux
 * consultations sans déplacement, aucune marge.
 */
class CreneauxService
{
    /** Heure de Kinshasa, quel que soit le fuseau de la valeur reçue. */
    public static function local(DateTimeInterface|string $instant): CarbonImmutable
    {
        return CarbonImmutable::parse($instant)->setTimezone(config('app.timezone'));
    }

    /**
     * Rendez-vous qui occupent le créneau du médecin à cet instant : confirmé,
     * ou en attente de paiement dont le délai n'est pas échu.
     */
    public static function occupants(Builder $requete, CarbonImmutable $maintenant): Builder
    {
        return $requete->where(fn (Builder $q) => $q
            ->where('statut', StatutRendezVous::Confirme->value)
            ->orWhere(fn (Builder $q) => $q
                ->where('statut', StatutRendezVous::EnAttentePaiement->value)
                ->where(fn (Builder $q) => $q->whereNull('expire_le')->orWhere('expire_le', '>', $maintenant))));
    }

    /**
     * Refuse un couple médecin / type qu'un patient ne peut pas réserver
     * (RDV-03) : médecin inactif ou non vérifié, type inactif, d'une autre
     * spécialité, ou dont le prix n'est pas encore fixé.
     *
     * @throws ReservationRefusee
     */
    public function verifierOffre(Medecin $medecin, TypeConsultation $type): void
    {
        if (! $medecin->estReservable()) {
            throw new ReservationRefusee('Ce médecin ne reçoit pas de rendez-vous en ce moment.');
        }

        if ($type->specialite_id !== $medecin->specialite_id) {
            throw new ReservationRefusee('Ce type de consultation n\'est pas proposé par ce médecin.');
        }

        $this->verifierType($type);
    }

    /**
     * Refuse un type que l'administration ne propose pas (ADM-01) : type
     * inactif, spécialité inactive, ou prix pas encore fixé. Les rendez-vous
     * déjà pris ne passent pas par ici : ils restent payables et reportables.
     *
     * @throws ReservationRefusee
     */
    public function verifierType(TypeConsultation $type): void
    {
        if (! $type->actif || ! Specialite::whereKey($type->specialite_id)->where('active', true)->exists()) {
            throw new ReservationRefusee('Ce type de consultation n\'est pas proposé en ce moment.');
        }

        if ($type->prix === null) {
            throw new ReservationRefusee('Le prix de cette consultation n\'est pas encore fixé : elle ne peut pas encore être réservée.');
        }
    }

    /**
     * Créneaux libres, du plus tôt au plus tard, sur l'horizon configuré
     * (aujourd'hui compris).
     *
     * @param  string|null  $ignorer  rendez-vous à ne pas compter comme occupant (son propre report)
     * @param  bool  $domicile  créneaux d'une visite à domicile (trajet compris)
     * @return list<CarbonImmutable>
     */
    public function creneaux(Medecin $medecin, TypeConsultation $type, ?string $ignorer = null, bool $domicile = false): array
    {
        if ($domicile && ! $medecin->visites_domicile) {
            return [];
        }

        $maintenant = CarbonImmutable::now(config('app.timezone'));
        $trajet = self::trajetMinutes();
        $auPlusTot = $maintenant->addMinutes((int) config('doc-and-i.rendez_vous.delai_minimum_minutes'));
        $premierJour = $maintenant->startOfDay();
        $finHorizon = $premierJour->addDays((int) config('doc-and-i.rendez_vous.horizon_jours'));
        $duree = $type->duree_minutes;

        $plages = $medecin->plages()->get()->groupBy('jour_semaine');

        $absences = $medecin->absences()
            ->where('debut', '<', $finHorizon)
            ->where('fin', '>', $maintenant)
            ->get(['debut', 'fin']);

        $occupes = self::occupants(RendezVous::query(), $maintenant)
            ->where('medecin_id', $medecin->id)
            ->where('debut', '<', $finHorizon->addMinutes($trajet))
            ->where('fin', '>', $maintenant->subMinutes($trajet))
            ->when($ignorer, fn (Builder $q) => $q->whereKeyNot($ignorer))
            ->get(['debut', 'fin', 'mode']);

        $creneaux = [];

        for ($jour = $premierJour; $jour < $finHorizon; $jour = $jour->addDay()) {
            foreach ($plages->get($jour->dayOfWeekIso, []) as $plage) {
                $finPlage = $jour->setTimeFromTimeString($plage->heure_fin);

                for ($debut = $jour->setTimeFromTimeString($plage->heure_debut); $debut->addMinutes($duree) <= $finPlage; $debut = $debut->addMinutes($duree)) {
                    $fin = $debut->addMinutes($duree);

                    if ($debut < $auPlusTot || $this->touche($absences, $debut, $fin) || $this->toucheAvecTrajet($occupes, $debut, $fin, $domicile, $trajet)) {
                        continue;
                    }

                    // Deux plages qui se recouvrent ne donnent pas deux fois la même heure.
                    $creneaux[$debut->getTimestamp()] = $debut;
                }
            }
        }

        ksort($creneaux);

        return array_values($creneaux);
    }

    /** Ce créneau fait-il partie de ceux que le service proposerait (à domicile : trajet compris) ? */
    public function estPropose(Medecin $medecin, TypeConsultation $type, DateTimeInterface $debut, ?string $ignorer = null, bool $domicile = false): bool
    {
        $instant = $debut->getTimestamp();

        foreach ($this->creneaux($medecin, $type, $ignorer, $domicile) as $creneau) {
            if ($creneau->getTimestamp() === $instant) {
                return true;
            }
        }

        return false;
    }

    /**
     * « Premier médecin disponible » (RDV-03) : les créneaux de tous les
     * médecins réservables de la spécialité du type. Chaque heure n'apparaît
     * qu'une fois, avec le premier médecin libre à cette heure. À domicile :
     * parmi les médecins qui se déplacent, trajet compris.
     *
     * @return list<array{debut: CarbonImmutable, medecin: Medecin}>
     */
    public function premiersDisponibles(TypeConsultation $type, bool $domicile = false): array
    {
        $medecins = Medecin::reservables()
            ->where('specialite_id', $type->specialite_id)
            ->when($domicile, fn (Builder $q) => $q->where('visites_domicile', true))
            ->with('user')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $creneaux = [];

        foreach ($medecins as $medecin) {
            foreach ($this->creneaux($medecin, $type, null, $domicile) as $debut) {
                $creneaux[$debut->getTimestamp()] ??= ['debut' => $debut, 'medecin' => $medecin];
            }
        }

        ksort($creneaux);

        return array_values($creneaux);
    }

    /**
     * Consultation du jour : heures de début libres chez ce médecin, de $de à
     * $a compris, toutes les $pas minutes, SANS tenir compte de ses plages (il
     * accepte de recevoir le patient en dehors). Une absence ou un rendez-vous
     * occupant les retire, marge de trajet comprise autour d'une visite à
     * domicile.
     *
     * @param  string|null  $ignorer  rendez-vous à ne pas compter comme occupant (sa propre reprise)
     * @return list<CarbonImmutable>
     */
    public function heuresLibres(Medecin $medecin, DateTimeInterface $de, DateTimeInterface $a, int $duree, int $pas, ?string $ignorer = null): array
    {
        $de = self::local($de);
        $a = self::local($a);
        if ($a < $de || $pas < 1 || $duree < 1) {
            return [];
        }

        $maintenant = CarbonImmutable::now(config('app.timezone'));
        $trajet = self::trajetMinutes();
        $finMax = $a->addMinutes($duree);

        $absences = $medecin->absences()
            ->where('debut', '<', $finMax)
            ->where('fin', '>', $de)
            ->get(['debut', 'fin']);

        $occupes = self::occupants(RendezVous::query(), $maintenant)
            ->where('medecin_id', $medecin->id)
            ->where('debut', '<', $finMax->addMinutes($trajet))
            ->where('fin', '>', $de->subMinutes($trajet))
            ->when($ignorer, fn (Builder $q) => $q->whereKeyNot($ignorer))
            ->get(['debut', 'fin', 'mode']);

        $heures = [];
        for ($debut = $de; $debut <= $a; $debut = $debut->addMinutes($pas)) {
            $fin = $debut->addMinutes($duree);
            if (! $this->touche($absences, $debut, $fin) && ! $this->toucheAvecTrajet($occupes, $debut, $fin, false, $trajet)) {
                $heures[] = $debut;
            }
        }

        return $heures;
    }

    /** Temps de trajet gardé libre autour d'une visite à domicile, en minutes. */
    public static function trajetMinutes(): int
    {
        return max(0, (int) config('doc-and-i.domicile.trajet_minutes'));
    }

    /**
     * Le créneau [$debut, $fin) touche-t-il un rendez-vous, marge de trajet
     * comprise quand l'un des deux est une visite à domicile ?
     *
     * @param  Collection<int, RendezVous>  $rendezVous
     */
    private function toucheAvecTrajet(Collection $rendezVous, CarbonImmutable $debut, CarbonImmutable $fin, bool $domicile, int $trajet): bool
    {
        foreach ($rendezVous as $rdv) {
            $marge = $domicile || $rdv->mode === ModeConsultation::Domicile ? $trajet : 0;
            if ($rdv->debut < $fin->addMinutes($marge) && $rdv->fin > $debut->subMinutes($marge)) {
                return true;
            }
        }

        return false;
    }

    /** @param  Collection<int, Model>  $periodes */
    private function touche(Collection $periodes, CarbonImmutable $debut, CarbonImmutable $fin): bool
    {
        foreach ($periodes as $periode) {
            if ($periode->debut < $fin && $periode->fin > $debut) {
                return true;
            }
        }

        return false;
    }
}
