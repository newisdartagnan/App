<?php

namespace App\Http\Controllers\RendezVous;

use App\Enums\ModeConsultation;
use App\Http\Controllers\Controller;
use App\Models\DemandeConsultation;
use App\Models\DemandeDuJour;
use App\Models\TypeConsultation;
use App\Services\RendezVous\Affichage;
use App\Services\RendezVous\ConsultationDuJourService;
use App\Services\RendezVous\CreneauxService;
use App\Services\RendezVous\ReservationRefusee;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Consultation du jour, côté patient : demande « aujourd'hui, au plus tard
 * à … » (vidéo ou téléphone), attente de la réponse d'un médecin de garde,
 * annulation tant que personne n'a accepté. Chaque action revérifie que la
 * demande appartient à CE patient (404 sinon).
 */
class ConsultationDuJourController extends Controller
{
    use ControleDuPatient;

    public function formulaire(Request $request, DemandeConsultation $demande, ConsultationDuJourService $service, CreneauxService $creneaux): Response|RedirectResponse
    {
        $this->assurerProprietaire($request, $demande);

        if ($redirection = $this->redirectionSiNonReservable($demande)) {
            return $redirection;
        }

        $choix = $request->validate(['type' => ['required', 'uuid']]);
        $type = TypeConsultation::where('actif', true)->find($choix['type']);
        try {
            $type ?? throw new ReservationRefusee('Ce type de consultation n\'est pas proposé.');
            $creneaux->verifierType($type);
        } catch (ReservationRefusee $e) {
            return redirect()->route('rdv.demande.choix', $demande)->withErrors(['choix' => $e->getMessage()]);
        }

        $maintenant = CarbonImmutable::now(config('app.timezone'));

        return Inertia::render('RendezVous/DemandeDuJour', [
            'demande' => ['id' => $demande->id, 'motif' => $demande->motif],
            'type' => [
                'id' => $type->id,
                'nom' => $type->nom,
                'duree_minutes' => $type->duree_minutes,
                'prix' => Affichage::montant($type->prix, $type->devise),
            ],
            'delais' => array_map(fn (int $minutes) => [
                'minutes' => $minutes,
                'libelle' => ConsultationDuJourService::libelleDelai($minutes),
                'heure' => ConsultationDuJourService::auPlusTard($minutes, $maintenant)->format('H:i'),
            ], ConsultationDuJourService::delais()),
            'medecinsDeGarde' => $service->medecinsDeGarde($type->specialite_id)->count(),
            'delaiPaiementMinutes' => (int) config('doc-and-i.rendez_vous.delai_paiement_minutes'),
            // Au téléphone, le médecin appelle le numéro du compte (vérifié par SMS).
            'telephone' => $request->user()->telephone,
        ]);
    }

    public function envoyer(Request $request, DemandeConsultation $demande, ConsultationDuJourService $service): RedirectResponse
    {
        $this->assurerProprietaire($request, $demande);

        if ($redirection = $this->redirectionSiNonReservable($demande)) {
            return $redirection;
        }

        $donnees = $request->validate([
            'type_consultation_id' => ['required', 'uuid', Rule::exists('types_consultation', 'id')->where('actif', true)],
            'mode' => ['required', Rule::in([ModeConsultation::Video->value, ModeConsultation::Telephone->value])],
            'delai_minutes' => ['required', 'integer', Rule::in(ConsultationDuJourService::delais())],
        ], [
            'type_consultation_id.*' => 'Ce type de consultation n\'est pas proposé.',
            'mode.*' => 'Choisissez : en vidéo ou par téléphone.',
            'delai_minutes.*' => 'Choisissez avant quelle heure vous devez être reçu.',
        ]);

        try {
            $demandeDuJour = $service->creer(
                $demande,
                TypeConsultation::findOrFail($donnees['type_consultation_id']),
                ModeConsultation::from($donnees['mode']),
                (int) $donnees['delai_minutes'],
            );
        } catch (ReservationRefusee $e) {
            return back()->withErrors(['du_jour' => $e->getMessage()]);
        }

        return redirect()->route('rdv.du-jour.voir', $demandeDuJour)
            ->with('succes', 'Demande envoyée aux médecins de garde.');
    }

    public function voir(Request $request, DemandeDuJour $demandeDuJour, ConsultationDuJourService $service): Response|RedirectResponse
    {
        $this->assurerProprietaire($request, $demandeDuJour);
        // Une demande échue apparaît tout de suite comme expirée, sans attendre la tâche planifiée.
        $service->expirerEchues($demandeDuJour->patient_id);

        $demandeDuJour = $demandeDuJour->fresh(['typeConsultation', 'demande']);
        if ($demandeDuJour->statut === DemandeDuJour::ACCEPTEE) {
            return redirect()->route('rdv.voir', $demandeDuJour->rendez_vous_id);
        }

        return Inertia::render('RendezVous/AttenteDuJour', [
            'demandeDuJour' => [
                'id' => $demandeDuJour->id,
                'statut' => $demandeDuJour->statut,
                'au_plus_tard' => Affichage::heure($demandeDuJour->au_plus_tard),
                'mode' => $demandeDuJour->mode->value,
                'mode_libelle' => $demandeDuJour->mode->libelle(),
                'medecins_alertes' => $demandeDuJour->medecins_alertes,
                'type' => $demandeDuJour->typeConsultation->nom,
                'prix' => Affichage::montant($demandeDuJour->typeConsultation->prix, $demandeDuJour->typeConsultation->devise),
                'demande_id' => $demandeDuJour->demande_id,
                // Expirée ou annulée : le patient peut choisir un créneau avec la même demande.
                'peut_choisir' => $demandeDuJour->demande->statut === 'ouverte',
            ],
            'delaiPaiementMinutes' => (int) config('doc-and-i.rendez_vous.delai_paiement_minutes'),
        ]);
    }

    public function annuler(Request $request, DemandeDuJour $demandeDuJour, ConsultationDuJourService $service): RedirectResponse
    {
        $this->assurerProprietaire($request, $demandeDuJour);

        try {
            $demandeDuJour = $service->annuler($demandeDuJour);
        } catch (ReservationRefusee $e) {
            return back()->withErrors(['du_jour' => $e->getMessage()]);
        }

        return redirect()->route('rdv.demande.choix', $demandeDuJour->demande_id)
            ->with('succes', 'Votre demande du jour est annulée. Vous pouvez choisir un créneau.');
    }
}
