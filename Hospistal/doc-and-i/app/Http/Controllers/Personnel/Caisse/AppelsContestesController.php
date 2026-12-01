<?php

namespace App\Http\Controllers\Personnel\Caisse;

use App\Models\RendezVous;
use App\Services\Teleconsultation\ConfirmationAppel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Appels téléphoniques contestés par le patient : maintenir les honoraires ou demander le remboursement (motif obligatoire). */
class AppelsContestesController extends ControleurCaisse
{
    public function __construct(private readonly ConfirmationAppel $confirmation) {}

    public function index(): Response
    {
        return Inertia::render('Personnel/Caisse/AppelsContestes', ['contestations' => $this->confirmation->contestationsATraiter()]);
    }

    public function traiter(Request $request, RendezVous $rendezVous): RedirectResponse
    {
        $donnees = $request->validate([
            'decision' => ['required', Rule::in([ConfirmationAppel::MAINTENIR, ConfirmationAppel::REMBOURSER])],
            'motif' => ['required', 'string', 'max:500'],
        ], [
            'decision.*' => 'Choisissez : maintenir les honoraires ou rembourser le patient.',
            'motif.*' => 'Expliquez la décision (500 caractères au plus).',
        ]);

        return $this->action(
            fn () => $this->confirmation->trancher($request->user(), $rendezVous, $donnees['decision'], $donnees['motif']),
            'contestation',
            $donnees['decision'] === ConfirmationAppel::REMBOURSER
                ? 'Remboursement demandé : un second agent doit le valider.'
                : 'Honoraires maintenus : la consultation entrera dans le prochain reversement.',
        );
    }
}
