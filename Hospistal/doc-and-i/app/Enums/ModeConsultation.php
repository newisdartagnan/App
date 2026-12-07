<?php

namespace App\Enums;

/**
 * Comment se déroule la consultation : appel vidéo dans l'application, appel
 * téléphonique du médecin, ou visite du médecin chez le patient.
 */
enum ModeConsultation: string
{
    case Video = 'video';
    case Telephone = 'telephone';
    case Domicile = 'domicile';

    public function libelle(): string
    {
        return match ($this) {
            self::Video => 'En vidéo',
            self::Telephone => 'Par téléphone',
            self::Domicile => 'À domicile',
        };
    }
}
