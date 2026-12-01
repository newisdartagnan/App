<?php

namespace App\Http\Controllers\Dossier;

use App\Http\Controllers\Controller;
use App\Models\CertificatMedical;
use App\Services\Dossier\DocumentCertificat;
use App\Services\RendezVous\Affichage;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as ReponseHttp;

/** « Mes certificats », côté patient. Seulement les siens. */
class MesCertificatsController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Dossier/MesCertificats', [
            'certificats' => CertificatMedical::where('patient_id', $request->user()->id)
                ->orderByDesc('signee_le')->orderByDesc('numero')->get()
                ->map(fn (CertificatMedical $c) => [
                    'id' => $c->id,
                    'numero' => $c->numero,
                    'type' => CertificatMedical::TYPES[$c->type],
                    'emis' => Affichage::jour($c->signee_le),
                    'medecin' => $c->medecin_nom,
                    'periode' => DocumentCertificat::periode($c),
                ]),
        ]);
    }

    public function pdf(Request $request, string $certificat, DocumentCertificat $document): ReponseHttp
    {
        // Cherché parmi les siens : celui d'un autre patient répond 404.
        return $document->pdf(CertificatMedical::where('patient_id', $request->user()->id)->findOrFail($certificat));
    }
}
