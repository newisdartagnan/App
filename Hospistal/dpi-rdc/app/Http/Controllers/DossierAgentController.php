<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\OutilsDeGestion;
use App\Models\AbsenceAgent;
use App\Models\Agent;
use App\Models\BulletinPaie;
use App\Services\EnvoiBulletinService;
use App\Services\PaieService;
use App\Services\PersonnelService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mon dossier : ce que chaque agent voit de lui-même — ses bulletins, ses
 * congés, ses avances — et ce qu'il peut demander. Rien de celui des autres.
 */
class DossierAgentController extends Controller
{
    use OutilsDeGestion;

    private function agent(): ?Agent
    {
        return Agent::with(['categorie', 'grade', 'service'])->where('user_id', auth()->id())->first();
    }

    public function index(PersonnelService $personnel): View
    {
        $agent = $this->agent();

        return view('compte.dossier', [
            'agent' => $agent,
            'conges' => $agent ? $personnel->conges($agent) : null,
            'absences' => $agent ? $agent->absences()->limit(20)->get() : collect(),
            'avances' => $agent ? $agent->avances()->limit(12)->get() : collect(),
            // Un bulletin en préparation peut encore changer : il ne se montre pas.
            'bulletins' => $agent ? BulletinPaie::with('periode')->where('agent_id', $agent->id)
                ->join('periodes_paie AS p', 'p.id', '=', 'bulletins_paie.periode_paie_id')->where('p.statut', '<>', 'brouillon')
                ->orderByDesc('p.mois')->select('bulletins_paie.*')->limit(24)->get() : collect(),
        ]);
    }

    public function bulletin(BulletinPaie $bulletin): View
    {
        $this->exigerLeSien($bulletin);

        return view('paie.bulletins-imprimer', [
            'bulletins' => collect([$bulletin->load(['lignes.rubrique', 'agent', 'periode', 'service'])]), 'periode' => $bulletin->periode,
            'pdf' => route('compte.bulletin.pdf', $bulletin),
        ]);
    }

    public function bulletinPdf(BulletinPaie $bulletin, EnvoiBulletinService $envois): Response
    {
        $this->exigerLeSien($bulletin);

        return $envois->telecharger($bulletin);
    }

    private function exigerLeSien(BulletinPaie $bulletin): void
    {
        abort_unless($bulletin->agent?->user_id === auth()->id() && $bulletin->periode->statut !== 'brouillon', 403, 'Ce bulletin n\'est pas le vôtre.');
    }

    public function demanderConge(Request $request, PersonnelService $personnel): RedirectResponse
    {
        $agent = $this->agent() ?? abort(403, 'Votre compte n\'est rattaché à aucune fiche du personnel.');
        $d = $request->validate([
            'type' => ['required', Rule::in(array_diff(array_keys(AbsenceAgent::TYPES), ['injustifiee', 'mise_a_pied']))],
            'du' => 'required|date', 'au' => 'required|date|after_or_equal:du', 'motif' => 'nullable|string|max:1000',
        ], ['au.after_or_equal' => 'Le dernier jour ne peut précéder le premier.']);

        return $this->tenter(fn () => $personnel->demanderAbsence($agent, $d['type'], $d['du'], $d['au'], $d['motif'] ?? null),
            fn ($a) => "Demande envoyée : {$a->jours} jour(s) ouvrable(s), du {$a->du->format('d/m/Y')} au {$a->au->format('d/m/Y')}.");
    }

    public function demanderAvance(Request $request, PaieService $paie): RedirectResponse
    {
        $agent = $this->agent() ?? abort(403, 'Votre compte n\'est rattaché à aucune fiche du personnel.');
        $d = $request->validate(['montant' => 'required|numeric|min:1', 'mensualites' => 'required|integer|min:1|max:12', 'motif' => 'required|string|max:1000'], ['motif.required' => 'Expliquez votre demande.']);

        return $this->tenter(fn () => $paie->demanderAvance($agent, (float) $d['montant'], (int) $d['mensualites'], now()->format('Y-m'), $d['motif']), 'Demande envoyée à la direction.');
    }
}
