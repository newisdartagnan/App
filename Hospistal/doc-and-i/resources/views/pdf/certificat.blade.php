<!DOCTYPE html>
{{-- Certificat médical en PDF. Aucune ressource externe (dompdf sans accès distant) ; QR code en SVG intégré. --}}
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>{{ $titre }} {{ $certificat->numero }}</title>
    <style>
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 12px; color: #1e293b; }
        .marque { font-size: 24px; font-weight: bold; letter-spacing: -0.5px; }
        .medi { color: #0060c8; }
        .home { color: #009860; }
        .devise-marque { color: #475569; font-size: 10px; }
        .entete { width: 100%; border-collapse: collapse; }
        .entete td { vertical-align: top; padding: 0; }
        h1 { font-size: 17px; margin: 18px 0 2px; }
        .corps { margin-top: 22px; line-height: 1.7; }
        .encadre { margin-top: 12px; padding: 8px; border: 1px solid #cbd5e1; }
        .qr { text-align: right; }
        .signature { margin-top: 28px; }
        .pied { margin-top: 28px; color: #64748b; font-size: 9px; }
    </style>
</head>
<body>
    <table class="entete">
        <tr>
            <td>
                <div class="marque"><span class="medi">MEDI</span><span class="home">HOME</span></div>
                <div class="devise-marque">La médecine vient à vous.</div>
                <h1>{{ $titre }}</h1>
                <div>n° {{ $certificat->numero }}</div>
            </td>
            <td class="qr">
                <img src="{{ $qr }}" width="120" height="120" alt="QR code de vérification">
            </td>
        </tr>
    </table>

    <div class="corps">
        <p>
            Je soussigné(e), {{ $medecin }}, médecin inscrit à l'Ordre sous le n° {{ $numeroOrdre }},
            certifie avoir examiné en consultation le {{ $jourConsultation }} :
        </p>
        <p><strong>{{ $patient }}</strong>@if ($naissance), né(e) le {{ $naissance }}@endif.</p>

        @if ($certificat->type === 'repos')
            <p>Son état de santé nécessite un repos {{ $periode }}.</p>
        @elseif ($certificat->type === 'aptitude')
            <p>Objet : {{ $certificat->objet }}.</p>
            <p>Conclusion : <strong>{{ $conclusion }}</strong>.</p>
        @else
            <p>Le présent document atteste de cette consultation.</p>
        @endif

        @if ($certificat->observations)
            <div class="encadre">{!! nl2br(e($certificat->observations)) !!}</div>
        @endif

        <p>Certificat établi à la demande de l'intéressé(e) et remis en main propre pour faire valoir ce que de droit.</p>
    </div>

    <div class="signature">
        Fait le {{ $date }} à {{ $heure }} (heure de Kinshasa).<br>
        {{ $medecin }} — signature électronique.
    </div>

    <p class="pied">
        Certificat signé électroniquement par le médecin, numéroté et non modifiable. Il ne mentionne aucun diagnostic (secret médical).
        Pour vérifier son authenticité, scannez le QR code ou ouvrez {{ $adresse }}.
    </p>
</body>
</html>
