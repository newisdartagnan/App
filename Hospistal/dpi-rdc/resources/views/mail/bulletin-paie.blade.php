<!DOCTYPE html>
<html lang="fr"><head><meta charset="utf-8"></head>
<body style="margin:0;padding:24px;background:#f3f4f6;font-family:Arial,Helvetica,sans-serif;color:#111;font-size:15px;line-height:1.5">
<div style="max-width:560px;margin:0 auto;background:#fff;border-radius:8px;padding:24px">
<p style="margin:0 0 16px;font-weight:bold;color:#0056b3">{{ $etablissement }}</p>
<p>Bonjour {{ $bulletin->agent?->prenom }},</p>
<p>Votre bulletin de paie <strong>{{ $bulletin->periode->duMois() }}</strong> est joint à ce message, au format PDF ({{ $bulletin->numero }}).</p>
<p>Une question sur une ligne ? Adressez-vous au service du personnel, avec ce numéro.</p>
<p style="margin:24px 0 0;font-size:13px;color:#555">Ce document est personnel. Si ce message ne vous est pas destiné, merci de le supprimer et de prévenir l'hôpital.</p>
</div></body></html>
