<?php

namespace App\Http\Controllers\Personnel\Medecin;

use App\Models\DemandeDuJour;
use App\Models\Medecin;
use App\Models\RendezVous;
use App\Services\RendezVous\Affichage;
use App\Services\RendezVous\ConsultationDuJourService;
use App\Services\RendezVous\ReservationRefusee;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Consultation du jour, côté médecin : sa garde (SMS des nouvelles demandes),
 * les demandes en attente de SA spécialité et l'acceptation à une heure
 * proposée. Avant l'acceptation, ni l'identité ni le motif du patient : le
 * type, le mode et l'heure limite seulement.
 */
class ConsultationsDuJourController extends ControleurMedecin
{
    private const FORMAT = 'Y-m-d H:i';

    public function __construct(private readonly ConsultationDuJourService $service) {}

    public function index(Request $request): Response
    {
        $medecin = $this->medecin($request);
        $maintenant = CarbonImmutable::now(config('app.timezone'));

        $demandes = ! $medecin->estReservable() ? collect() : DemandeDuJour::query()
            ->where('statut', DemandeDuJour::EN_ATTENTE)
            ->where('specialite_id', $medecin->specialite_id)
            ->with('typeConsultation')
            ->orderBy('au_plus_tard')
            ->orderBy('created_at')
            ->get()
            ->reject(fn (DemandeDuJour $d) => ConsultationDuJourService::estEchue($d, $maintenant));

        return Inertia::render('Personnel/Medecin/ConsultationsDuJour', [
            'garde' => [
                'active' => $medecin->estDeGarde(),
                'jusqu_a' => $medecin->estDeGarde() ? Affichage::heure($medecin->garde_jusqu_a) : null,
                'durees' => ConsultationDuJourService::gardes(),
            ],
            'reservable' => $medecin->estReservable(),
            'demandes' => $demandes->map(fn (DemandeDuJour $d) => [
                'id' => $d->id,
                'type' => $d->typeConsultation->nom,
                'duree_minutes' => $d->typeConsultation->duree_minutes,
                'prix' => Affichage::montant($d->typeConsultation->prix, $d->typeConsultation->devise),
                'mode' => $d->mode->value,
                'mode_libelle' => $d->mode->libelle(),
                'au_plus_tard' => Affichage::heure($d->au_plus_tard),
                'heures' => array_map(fn (CarbonImmutable $h) => [
                    'valeur' => $h->format(self::FORMAT),
                    'libelle' => $h->format('H:i').' ('.$this->dans($h, $maintenant).')',
                ], $this->service->heuresProposees($d, $medecin, $d->typeConsultation)),
            ])->values(),
            'accepteesParMoi' => $this->accepteesAujourdhui($medecin, $maintenant),
            'delaiPaiementMinutes' => (int) config('doc-and-i.rendez_vous.delai_paiement_minutes'),
        ]);
    }

    public function accepter(Request $request, DemandeDuJour $demandeDuJour): RedirectResponse
    {
        $medecin = $this->medecin($request);
        // Relation de soin : seules les demandes de SA spécialité existent pour lui.
        abort_unless($demandeDuJour->specialite_id === $medecin->specialite_id, 404);

        $donnees = $request->validate(['debut' => ['required', 'date_format:'.self::FORMAT]], [
            'debut.*' => 'Choisissez une des heures proposées.',
        ]);

        try {
            $rdv = $this->service->accepter($demandeDuJour, $medecin,
                CarbonImmutable::createFromFormat(self::FORMAT, $donnees['debut'], config('app.timezone'))->startOfMinute());
        } catch (ReservationRefusee $e) {
            return back()->withErrors(['acceptation' => $e->getMessage()]);
        }

        $delai = (int) config('doc-and-i.rendez_vous.delai_paiement_minutes');

        return redirect()->route('personnel.medecin.du-jour')->with('succes',
            'Consultation acceptée pour '.Affichage::heure($rdv->debut).". Le patient a {$delai} minutes pour payer ; vous recevrez un SMS dès qu'elle sera confirmée.");
    }

    public function prendreGarde(Request $request): RedirectResponse
    {
        $medecin = $this->medecin($request);
        $donnees = $request->validate(['heures' => ['required', 'integer', Rule::in(ConsultationDuJourService::gardes())]], [
            'heures.*' => 'Choisissez une des durées proposées.',
        ]);

        try {
            $this->service->prendreGarde($medecin, (int) $donnees['heures']);
        } catch (ReservationRefusee $e) {
            return back()->withErrors(['garde' => $e->getMessage()]);
        }

        return back()->with('succes', 'Vous êtes de garde jusqu\'à '.Affichage::heure($medecin->garde_jusqu_a)
            .' : vous recevrez un SMS à chaque nouvelle demande de consultation du jour.');
    }

    public function arreterGarde(Request $request): RedirectResponse
    {
        $this->service->arreterGarde($this->medecin($request));

        return back()->with('succes', 'Garde arrêtée : vous ne recevez plus de SMS pour les demandes du jour.');
    }

    /** Consultations du jour acceptées aujourd'hui par ce médecin, et l'état de leur paiement. */
    private function accepteesAujourdhui(Medecin $medecin, CarbonImmutable $maintenant): array
    {
        return RendezVous::query()
            ->where('medecin_id', $medecin->id)
            ->whereNotNull('demande_du_jour_id')
            ->where('debut', '>=', $maintenant->startOfDay())
            ->where('debut', '<', $maintenant->startOfDay()->addDay())
            ->with('typeConsultation')
            ->orderBy('debut')
            ->get()
            ->map(fn (RendezVous $rdv) => [
                'id' => $rdv->id,
                'heure' => Affichage::heure($rdv->debut),
                'type' => $rdv->typeConsultation->nom,
                'mode_libelle' => $rdv->mode->libelle(),
                'statut' => $rdv->statut->value,
                'statut_libelle' => $rdv->statut->libelle(),
            ])->all();
    }

    /** « dans 20 min », « dans 1 h 05 », « dans 2 h ». */
    private function dans(CarbonImmutable $debut, CarbonImmutable $maintenant): string
    {
        $minutes = intdiv(max(0, $debut->getTimestamp() - $maintenant->getTimestamp()), 60);

        return match (true) {
            $minutes < 60 => "dans {$minutes} min",
            $minutes % 60 === 0 => 'dans '.intdiv($minutes, 60).' h',
            default => sprintf('dans %d h %02d', intdiv($minutes, 60), $minutes % 60),
        };
    }
}
