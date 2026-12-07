<?php

namespace App\Http\Controllers\RendezVous;

use App\Enums\ModeConsultation;
use App\Enums\StatutRendezVous;
use App\Http\Controllers\Controller;
use App\Models\DemandeConsultation;
use App\Models\Medecin;
use App\Models\RendezVous;
use App\Models\TypeConsultation;
use App\Models\ZoneDomicile;
use App\Services\RendezVous\Affichage;
use App\Services\RendezVous\CreneauxService;
use App\Services\RendezVous\ReservationRefusee;
use App\Services\RendezVous\ReservationService;
use App\Services\RendezVous\VisiteDomicile;
use App\Support\Montant;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * RDV-03 à RDV-05 : créneaux proposés et réservation avec blocage. Le patient
 * choisit aussi le mode : vidéo, téléphone, ou visite à domicile (médecin qui
 * se déplace, commune desservie, adresse ; créneaux qui laissent le trajet).
 */
class ReservationController extends Controller
{
    use ControleDuPatient;

    public const PREMIER_DISPONIBLE = 'premier';

    public function creneaux(Request $request, DemandeConsultation $demande, CreneauxService $creneaux): Response|RedirectResponse
    {
        $this->assurerProprietaire($request, $demande);

        if ($redirection = $this->redirectionSiNonReservable($demande)) {
            return $redirection;
        }

        $choix = $request->validate([
            'type' => ['required', 'uuid'],
            'medecin' => ['required', 'string'],
        ]);
        $versChoix = fn (string $message) => redirect()->route('rdv.demande.choix', $demande)->withErrors(['choix' => $message]);

        $type = TypeConsultation::where('actif', true)->find($choix['type']);
        if (! $type) {
            return $versChoix('Ce type de consultation n\'est pas proposé.');
        }

        if ($choix['medecin'] === self::PREMIER_DISPONIBLE) {
            $medecin = null;
            try {
                $creneaux->verifierType($type);
            } catch (ReservationRefusee $e) {
                return $versChoix($e->getMessage());
            }
            $liste = $creneaux->premiersDisponibles($type);
        } else {
            $medecin = str($choix['medecin'])->isUuid() ? Medecin::with('user')->find($choix['medecin']) : null;
            try {
                $medecin ?? throw new ReservationRefusee('Ce médecin ne reçoit pas de rendez-vous en ce moment.');
                $creneaux->verifierOffre($medecin, $type);
            } catch (ReservationRefusee $e) {
                return $versChoix($e->getMessage());
            }
            $liste = array_map(fn ($debut) => ['debut' => $debut, 'medecin' => $medecin], $creneaux->creneaux($medecin, $type));
        }

        $domicile = $this->offreDomicile($type, $medecin);
        $listeDomicile = match (true) {
            $domicile === null => [],
            $medecin === null => $creneaux->premiersDisponibles($type, true),
            default => array_map(fn ($debut) => ['debut' => $debut, 'medecin' => $medecin], $creneaux->creneaux($medecin, $type, null, true)),
        };

        $attente = RendezVous::where('patient_id', $request->user()->id)
            ->where('statut', StatutRendezVous::EnAttentePaiement->value)
            ->where('expire_le', '>', CarbonImmutable::now())
            ->first();

        return Inertia::render('RendezVous/Creneaux', [
            'demande' => ['id' => $demande->id],
            'type' => [
                'id' => $type->id,
                'nom' => $type->nom,
                'duree_minutes' => $type->duree_minutes,
                'prix' => Affichage::montant($type->prix, $type->devise),
            ],
            'medecin' => $medecin ? ['id' => $medecin->id, 'nom' => Affichage::medecin($medecin)] : null,
            'jours' => Affichage::parJour($liste),
            // Visite à domicile : communes desservies (frais, prix total) et créneaux qui laissent le trajet ; null sans offre.
            'domicile' => $domicile,
            'joursDomicile' => Affichage::parJour($listeDomicile),
            'delaiPaiementMinutes' => (int) config('doc-and-i.rendez_vous.delai_paiement_minutes'),
            'attenteEnCours' => $attente?->id,
        ]);
    }

    public function reserver(Request $request, DemandeConsultation $demande, ReservationService $service): RedirectResponse
    {
        $this->assurerProprietaire($request, $demande);

        if ($demande->statut === 'orientee_urgence') {
            return redirect()->route('rdv.demande.urgence', $demande);
        }

        $donnees = $request->validate([
            'medecin_id' => ['required', 'uuid'],
            'type_consultation_id' => ['required', 'uuid'],
            'debut' => ['required', 'date'],
            'mode' => ['nullable', Rule::enum(ModeConsultation::class)],
            // À domicile seulement : la commune (ouverte, revérifiée par le service), l'adresse, un repère.
            'commune' => ['exclude_unless:mode,domicile', 'required', 'string', 'max:40',
                Rule::exists('zones_domicile', 'commune')->where('active', true)],
            'adresse' => ['exclude_unless:mode,domicile', 'required', 'string', 'min:10', 'max:500'],
            'repere' => ['exclude_unless:mode,domicile', 'nullable', 'string', 'max:255'],
        ], [
            // Messages propres au domicile d'abord : le joker « *.required » ci-dessous les masquerait.
            'commune.exists' => 'Pas encore de visite à domicile dans cette commune.',
            'commune.*' => 'Choisissez votre commune.',
            'adresse.required' => 'Indiquez votre adresse : avenue, numéro, quartier.',
            'adresse.min' => 'Écrivez l\'adresse complète : avenue, numéro, quartier.',
            'adresse.*' => 'L\'adresse est trop longue : 500 caractères au plus.',
            'repere.*' => 'Le repère est trop long : 255 caractères au plus.',
            '*.required' => 'Choisissez un créneau.',
            '*.uuid' => 'Choisissez un créneau.',
            'debut.date' => 'Choisissez un créneau.',
            'mode' => 'Choisissez : vidéo, téléphone ou à domicile.',
        ]);

        $medecin = Medecin::find($donnees['medecin_id']);
        $type = TypeConsultation::find($donnees['type_consultation_id']);

        try {
            if (! $medecin || ! $type) {
                throw new ReservationRefusee('Ce créneau n\'est plus disponible. Choisissez-en un autre.');
            }
            $mode = ModeConsultation::tryFrom((string) ($donnees['mode'] ?? '')) ?? ModeConsultation::Video;
            $rdv = $service->reserver($demande, $medecin, $type, CarbonImmutable::parse($donnees['debut']), $mode,
                $mode === ModeConsultation::Domicile ? VisiteDomicile::depuis($donnees) : null);
        } catch (ReservationRefusee $e) {
            return back()->withErrors(['creneau' => $e->getMessage()]);
        }

        return redirect()->route('rdv.voir', $rdv)
            ->with('succes', 'Créneau réservé pour vous pendant '.config('doc-and-i.rendez_vous.delai_paiement_minutes').' minutes.');
    }

    /**
     * Offre de visite à domicile pour ce type : un médecin qui se déplace (celui
     * choisi, ou l'un des médecins de la spécialité) et au moins une commune
     * ouverte dont les frais sont dans la devise de la consultation ; null sinon.
     */
    private function offreDomicile(TypeConsultation $type, ?Medecin $medecin): ?array
    {
        $seDeplace = $medecin !== null
            ? $medecin->visites_domicile
            : Medecin::reservables()->where('specialite_id', $type->specialite_id)->where('visites_domicile', true)->exists();
        $zones = $seDeplace ? ZoneDomicile::desservies($type->devise)->get() : collect();

        if ($zones->isEmpty()) {
            return null;
        }

        return [
            'zones' => $zones->map(fn (ZoneDomicile $zone) => [
                'commune' => $zone->commune,
                'frais' => Affichage::montant((string) $zone->frais, $zone->devise),
                'total' => Affichage::montant(Montant::depuisCentimes(Montant::enCentimes((string) $type->prix) + Montant::enCentimes((string) $zone->frais)), $type->devise),
            ])->values()->all(),
            'trajetMinutes' => CreneauxService::trajetMinutes(),
        ];
    }
}
