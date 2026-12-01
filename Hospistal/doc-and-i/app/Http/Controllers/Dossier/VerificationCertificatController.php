<?php

namespace App\Http\Controllers\Dossier;

use App\Http\Controllers\Controller;
use App\Services\Dossier\DocumentCertificat;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Page publique de vérification d'un certificat (QR code lu par
 * l'employeur, l'école…). Hors connexion, débit limité, jamais en cache ;
 * un code inconnu reçoit la même réponse qu'il ait existé ou non.
 */
class VerificationCertificatController extends Controller
{
    public function __invoke(Request $request, string $code, DocumentCertificat $document): Response
    {
        return Inertia::render('Dossier/VerificationCertificat', ['verification' => $document->verifier($code)])
            ->toResponse($request)
            ->withHeaders([
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Robots-Tag' => 'noindex, nofollow',
            ]);
    }
}
