<?php

namespace App\Http\Controllers;

use App\Services\AideCliniqueService;
use App\Services\AssistantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * L'assistant intégré : une page de questions-réponses et deux services
 * appelés par les écrans (suggestions de diagnostics). Tout se calcule sur
 * le serveur de l'établissement ; aucune requête ne part vers Internet.
 */
class AssistantController extends Controller
{
    public function __construct(private readonly AssistantService $assistant) {}

    public function index(Request $request): View
    {
        $question = trim((string) $request->query('q', ''));

        return view('assistant.index', [
            'question' => $question,
            'reponse' => $this->assistant->repondre($request->user(), $question),
        ]);
    }

    public function demander(Request $request): JsonResponse
    {
        $donnees = $request->validate(['question' => 'required|string|max:500']);

        return response()->json($this->assistant->repondre($request->user(), $donnees['question']));
    }

    /** Diagnostics évoqués par le texte saisi dans la consultation. */
    public function diagnostics(Request $request, AideCliniqueService $clinique): JsonResponse
    {
        abort_unless($request->user()->can('consultation.create') || $request->user()->can('consultation.view')
            || $request->user()->hasAnyRole(['super_admin', 'directeur']), 403);
        $texte = (string) $request->input('texte', '');

        return response()->json(['suggestions' => $clinique->suggererDiagnostics(mb_substr($texte, 0, 5000))->values()]);
    }
}
