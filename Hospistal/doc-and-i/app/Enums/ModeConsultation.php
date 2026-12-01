<?php

namespace App\Enums;

/** Comment se déroule la consultation : appel vidéo dans l'application, ou appel téléphonique du médecin. */
enum ModeConsultation: string
{
    case Video = 'video';
    case Telephone = 'telephone';

    public function libelle(): string
    {
        return match ($this) {
            self::Video => 'En vidéo',
            self::Telephone => 'Par téléphone',
        };
    }
}
