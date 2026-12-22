<?php

namespace App\Http\Controllers\Personnel\Medecin;

use App\Models\DemandeDuJour;
use App\Services\Personnel\AgendaMedecinService;
use App\Services\RendezVous\Affichage;
use App\Services\RendezVous\ConsultationDuJourService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AccueilMedecinController extends ControleurMedecin
{
    public function __invoke(Request $request, AgendaMedecinService $agenda): Response
    {
        $medecin = $this->medecin($request)->load('specialite', 'user');

        return Inertia::render('Personnel/Medecin/Accueil', [
            'medecin' => [
                'nom' => trim('Dr '.$medecin->user->prenom.' '.mb_strtoupper((string) $medecin->user->nom)),
                'specialite' => $medecin->specialite->nom,
                'numeroOrdre' => $medecin->numero_ordre,
                // CPT-05 : tant que l'Ordre n'est pas vérifié, aucun patient ne le voit.
                'verifie' => $medecin->ordre_verifie_le !== null,
                'actif' => $medecin->actif,
            ],
            'resume' => [
                'rendezVousAVenir' => $agenda->nombreAVenir($medecin),
                'plages' => $medecin->plages()->count(),
                'absencesAVenir' => $medecin->absences()->where('fin', '>', now())->count(),
                // Consultation du jour : demandes de sa spécialité encore acceptables.
                'demandesDuJour' => $medecin->estReservable() ? DemandeDuJour::where('statut', DemandeDuJour::EN_ATTENTE)
                    ->where('specialite_id', $medecin->specialite_id)
                    ->get(['id', 'statut', 'au_plus_tard'])
                    ->reject(fn (DemandeDuJour $d) => ConsultationDuJourService::estEchue($d, CarbonImmutable::now()))
                    ->count() : 0,
                'gardeJusqua' => $medecin->estDeGarde() ? Affichage::heure($medecin->garde_jusqu_a) : null,
            ],
        ]);
    }
}
