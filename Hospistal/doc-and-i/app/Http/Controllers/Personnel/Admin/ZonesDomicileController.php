<?php

namespace App\Http\Controllers\Personnel\Admin;

use App\Http\Controllers\Controller;
use App\Models\ZoneDomicile;
use App\Services\Administration\ZonesDomicileService;
use App\Services\RendezVous\CreneauxService;
use App\Services\Teleconsultation\FinConsultation;
use App\Support\Montant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ADM-01 : visites à domicile, communes desservies et frais de déplacement.
 * Route réservée au rôle admin_fonctionnel (routes/admin.php).
 */
class ZonesDomicileController extends Controller
{
    public function __construct(private readonly ZonesDomicileService $zones) {}

    public function index(): Response
    {
        return Inertia::render('Personnel/Admin/ZonesDomicile', [
            'zones' => ZoneDomicile::orderBy('commune')->get()->map(fn (ZoneDomicile $z) => [
                'id' => $z->id,
                'commune' => $z->commune,
                'frais' => $z->frais === null ? null : (string) $z->frais,
                'frais_affiche' => $z->frais === null ? null : Montant::afficher((string) $z->frais, $z->devise),
                'devise' => $z->devise,
                'active' => $z->active,
            ])->values(),
            // Réglages du serveur, rappelés à l'écran (à confirmer par le client).
            'trajetMinutes' => CreneauxService::trajetMinutes(),
            'retardMinutes' => FinConsultation::retardDomicileMinutes(),
        ]);
    }

    public function modifier(Request $request, ZoneDomicile $zone): RedirectResponse
    {
        $donnees = $request->validate([
            'frais' => ['nullable', 'string', 'max:20'],
            'devise' => ['required', 'string'],
            'active' => ['required', 'boolean'],
        ], [
            'frais.*' => 'Frais illisibles : écrivez par exemple 5 ou 5.50.',
            'devise.*' => 'Choisissez USD ou CDF.',
            'active.*' => 'Indiquez si la commune est ouverte.',
        ]);

        if (! $this->zones->modifier($request->user(), $zone, $donnees)) {
            return back()->with('succes', 'Aucun changement.');
        }

        $z = $zone->fresh();
        $frais = $z->frais === null ? null : Montant::afficher((string) $z->frais, $z->devise);

        return back()->with('succes', match (true) {
            $z->active && (string) $z->frais === '0.00' => "{$z->commune} : visites à domicile ouvertes, déplacement offert.",
            $z->active => "{$z->commune} : visites à domicile ouvertes, frais de déplacement {$frais}.",
            $frais !== null && $zone->active === false => "{$z->commune} : frais enregistrés ({$frais}), commune encore fermée.",
            default => "{$z->commune} : plus de nouvelle visite à domicile. Les visites déjà réservées sont maintenues.",
        });
    }
}
