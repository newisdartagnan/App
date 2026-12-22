<?php

namespace App\Mail;

use App\Models\BulletinPaie;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Le bulletin du mois, joint en PDF. Aucun montant dans le message. */
class BulletinPaieMail extends Mailable
{
    public function __construct(public BulletinPaie $bulletin, private readonly string $pdf, private readonly string $fichier) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Votre bulletin de paie — '.$this->bulletin->periode->libelleMois());
    }

    public function content(): Content
    {
        return new Content(view: 'mail.bulletin-paie', text: 'mail.bulletin-paie-texte', with: [
            'etablissement' => config('dpi.establishment_name', config('app.name')),
        ]);
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->pdf, $this->fichier)->withMime('application/pdf')];
    }
}
