<!DOCTYPE html>
<html lang="fr"><head><meta charset="utf-8"><title>Bulletin de paie {{ $b->numero }}</title>
@include('paie._bulletin-style')
<style>
    @page { margin: 14mm 14mm; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111; }
    .entete { border-bottom: 3px solid #0056b3; padding-bottom: 6px; margin-bottom: 10px; }
    .entete h1 { color: #0056b3; font-size: 14px; margin: 0; }
    h2 { text-align: center; font-size: 13px; color: #0056b3; text-transform: uppercase; margin: 8px 0 12px; }
    .projet { color: #c1121f; font-weight: bold; }
    .pied { margin-top: 28px; font-size: 8px; color: #777; text-align: center; }
</style></head>
<body>
<div class="entete"><h1>{{ mb_strtoupper(config('dpi.establishment_name', 'DPI-RDC')) }}</h1></div>
<h2>Bulletin de paie — {{ $periode->libelleMois() }}</h2>
@if($periode->statut === 'brouillon')<p class="projet">Projet : cette paie n'est pas encore validée.</p>@endif
@include('paie._bulletin')
<p class="pied">Document personnel, à conserver. Édité le {{ now()->format('d/m/Y à H:i') }}.</p>
</body></html>
