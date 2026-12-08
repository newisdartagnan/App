<?php

namespace App\Http\Controllers\RendezVous;

use App\Http\Controllers\Controller;
use App\Models\RendezVous;
use App\Services\Teleconsultation\AccesRefuse;
use App\Services\Teleconsultation\ConfirmationAppel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Au téléphone et à domicile : le patient confirme (ou conteste) l'appel ou la
 * venue du médecin, ou l'absence que le médecin a notée. Seulement pour SES
 * rendez-vous.
 */
class ConfirmationAppelController extends Controller
{
    use ControleDuPatient;

    public function __invoke(Request $request, RendezVous $rendezVous, ConfirmationAppel $confirmation): RedirectResponse
    {
        $this->assurerProprietaire($request, $rendezVous);
        $donnees = $request->validate(
            ['reponse' => ['required', 'string', Rule::in([ConfirmationAppel::CONFIRME, ConfirmationAppel::CONTESTE])]],
            ['reponse.*' => 'Choisissez une réponse.'],
        );

        try {
            $confirmation->repondre($request->user(), $rendezVous, $donnees['reponse']);
        } catch (AccesRefuse $refus) {
            return back()->withErrors(['appel' => $refus->getMessage()]);
        }

        return back()->with('succes', ConfirmationAppel::merci($rendezVous, $donnees['reponse']));
    }
}
