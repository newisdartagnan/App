<?php

namespace App\Services\Dossier;

use App\Models\CertificatMedical;
use App\Support\CodeQr;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Symfony\Component\HttpFoundation\Response;

/**
 * Le certificat hors de l'application : son PDF (remis à l'employeur, à
 * l'école…) et la page publique de vérification de son QR code. Même
 * principe que DocumentOrdonnance : aucune ressource externe, identités
 * figées à la signature, patient par ses initiales à la vérification,
 * réponse neutre pour un code inconnu.
 */
final class DocumentCertificat
{
    public const FORMAT_CODE = '/^[A-Za-z0-9]{32}$/';

    public function pdf(CertificatMedical $certificat): Response
    {
        return Pdf::setOption(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false])
            ->loadView('pdf.certificat', $this->donneesPdf($certificat))
            ->download($certificat->numero.'.pdf')
            ->withHeaders(['Cache-Control' => 'private, no-store, max-age=0']);
    }

    public function donneesPdf(CertificatMedical $certificat): array
    {
        $signe = $certificat->signee_le->setTimezone('Africa/Kinshasa');
        $url = self::adresseVerification($certificat);
        $naissance = $certificat->getAttributes()['patient_naissance'] ?? null;

        return [
            'certificat' => $certificat,
            'titre' => CertificatMedical::TYPES[$certificat->type],
            'date' => $signe->format('d/m/Y'),
            'heure' => $signe->format('H:i'),
            'jourConsultation' => self::jourEnLettres($certificat),
            'periode' => self::periode($certificat),
            'conclusion' => $certificat->conclusion ? CertificatMedical::CONCLUSIONS[$certificat->conclusion] : null,
            'medecin' => $certificat->medecin_nom,
            'numeroOrdre' => $certificat->medecin_numero_ordre,
            'patient' => $certificat->patient_nom,
            'naissance' => $naissance ? CarbonImmutable::parse($naissance)->format('d/m/Y') : null,
            'qr' => CodeQr::svgEnDataUri($url, 160),
            'adresse' => $url,
        ];
    }

    /** null : code inconnu ou mal formé (réponse neutre). */
    public function verifier(string $code): ?array
    {
        if (preg_match(self::FORMAT_CODE, $code) !== 1) {
            return null;
        }
        $certificat = CertificatMedical::where('code_verification', $code)->first();
        if ($certificat === null) {
            return null;
        }

        return [
            'statut' => CertificatService::estAuthentique($certificat) ? 'authentique' : 'altere',
            'numero' => $certificat->numero,
            'type' => CertificatMedical::TYPES[$certificat->type],
            'date' => $certificat->signee_le->setTimezone('Africa/Kinshasa')->format('d/m/Y'),
            'consultation' => self::jourEnLettres($certificat),
            'periode' => self::periode($certificat),
            'objet' => $certificat->objet,
            'conclusion' => $certificat->conclusion ? CertificatMedical::CONCLUSIONS[$certificat->conclusion] : null,
            'medecin' => $certificat->medecin_nom,
            'numeroOrdre' => $certificat->medecin_numero_ordre,
            'patient' => self::initiales(...preg_split('/\s+/u', trim($certificat->patient_nom))),
        ];
    }

    public static function adresseVerification(CertificatMedical $certificat): string
    {
        return route('certificat.verification', ['code' => $certificat->code_verification]);
    }

    /** « du 07/12/2026 au 09/12/2026 inclus (3 jours) », pour un repos. */
    public static function periode(CertificatMedical $c): ?string
    {
        $jours = $c->jours();
        if ($jours === null) {
            return null;
        }

        return 'du '.$c->date_debut->format('d/m/Y').' au '.$c->date_fin->format('d/m/Y').' inclus ('.$jours.' jour'.($jours > 1 ? 's' : '').')';
    }

    /** « lundi 7 décembre 2026 » */
    public static function jourEnLettres(CertificatMedical $c): string
    {
        return CarbonImmutable::parse($c->getAttributes()['consultation_le'])->locale('fr')->isoFormat('dddd D MMMM YYYY');
    }

    public static function initiales(?string ...$noms): string
    {
        return DocumentOrdonnance::initiales(...$noms);
    }
}
