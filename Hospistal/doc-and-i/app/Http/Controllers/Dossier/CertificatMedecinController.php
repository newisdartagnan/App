<?php

namespace App\Http\Controllers\Dossier;

use App\Http\Controllers\Teleconsultation\ConsultationJsonController;
use App\Models\CertificatMedical;
use App\Services\Dossier\AccesDossier;
use App\Services\Dossier\CertificatService;
use App\Services\Dossier\DocumentCertificat;
use App\Services\Dossier\JournalAccesDossier;
use App\Services\Dossier\RedactionConsultation;
use App\Services\Teleconsultation\AccesRefuse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Certificats médicaux, côté médecin : ceux de CE rendez-vous, émission, PDF des siens. */
class CertificatMedecinController extends ConsultationJsonController
{
    public function __construct(private readonly CertificatService $certificats) {}

    public function lister(Request $request, string $rendezVous): Response
    {
        return $this->repondre(fn () => $this->certificats->duRendezVous($request->user(), $this->rendezVous($rendezVous)));
    }

    public function emettre(Request $request, string $rendezVous): Response
    {
        return $this->repondre(function () use ($request, $rendezVous) {
            $rdv = $this->rendezVous($rendezVous);
            $certificat = $this->certificats->emettre($request->user(), $rdv,
                $request->only(['cle', 'type', 'date_debut', 'date_fin', 'objet', 'conclusion', 'observations']));

            return ['message' => 'Certificat '.$certificat->numero.' émis. Le patient est prévenu par SMS.', 'certificat' => CertificatService::presenter($certificat)]
                + $this->certificats->duRendezVous($request->user(), $rdv);
        }, 201);
    }

    /** Le PDF d'un de SES certificats, tant que la relation de soin dure ; sinon 404. Noté au journal des accès. */
    public function pdf(Request $request, string $certificat, AccesDossier $acces, RedactionConsultation $redaction, JournalAccesDossier $journal, DocumentCertificat $document): Response
    {
        $medecin = $acces->medecinDe($request->user()) ?? abort(404);
        $trouve = CertificatMedical::with('rendezVous')->where('medecin_id', $medecin->id)->findOrFail($certificat);
        try {
            $redaction->exigerLecteur($request->user(), $trouve->rendezVous);
        } catch (AccesRefuse) {
            abort(404);
        }

        $journal->noter($request->user(), $trouve->patient_id, 'certificat_pdf', $trouve->id);

        return $document->pdf($trouve);
    }
}
