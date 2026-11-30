<?php

namespace App\Http\Controllers\Dossier;

use App\Http\Controllers\Teleconsultation\ConsultationJsonController;
use App\Services\Dossier\ResumeService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Résumé de fin de consultation, côté médecin : ceux de CE rendez-vous, envoi au patient. */
class ResumeMedecinController extends ConsultationJsonController
{
    public function __construct(private readonly ResumeService $resumes) {}

    public function lister(Request $request, string $rendezVous): Response
    {
        return $this->repondre(fn () => $this->resumes->duRendezVous($request->user(), $this->rendezVous($rendezVous)));
    }

    public function envoyer(Request $request, string $rendezVous): Response
    {
        return $this->repondre(function () use ($request, $rendezVous) {
            $rdv = $this->rendezVous($rendezVous);
            $this->resumes->envoyer($request->user(), $rdv, $request->only(['cle', 'synthese', 'conseils', 'signes_alerte', 'controle']));

            return ['message' => 'Résumé envoyé au patient.'] + $this->resumes->duRendezVous($request->user(), $rdv);
        }, 201);
    }
}
