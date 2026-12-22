<?php

namespace App\Services;

use App\Models\AbsenceAgent;
use App\Models\Agent;
use App\Models\CategorieAgent;
use App\Models\ContratAgent;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Fiches du personnel, congés et alertes de fin de contrat. */
class PersonnelService
{
    /** Alerte quand un contrat finit dans ce délai. */
    public const ALERTE_CONTRAT = 60;

    /** Jours de congé annuel acquis par an, à défaut de réglage. */
    public const CONGE_ANNUEL = 18;

    /** Rôle dans l'application => catégorie de départ. */
    private const ROLES = [
        'medecin' => 'MED-GEN', 'pharmacien' => 'PHA', 'infirmier_chef' => 'INF-A1', 'infirmier' => 'INF-A2',
        'laborantin' => 'LAB', 'radiologue' => 'IMG', 'caissier' => 'ADM', 'chef_facturation' => 'ADM',
        'comptable' => 'ADM', 'gestionnaire_rh' => 'ADM', 'agent_admin' => 'ADM', 'directeur' => 'ADM',
    ];

    public function matricule(): string
    {
        $n = Agent::where('matricule', 'like', 'AG-%')->count() + 1;
        do {
            $matricule = sprintf('AG-%04d', $n++);
        } while (Agent::where('matricule', $matricule)->exists());

        return $matricule;
    }

    /** Comptes de l'application qui n'ont pas encore de fiche. */
    public function comptesSansFiche(): Collection
    {
        return User::with('roles')->where('is_active', true)
            ->whereNotIn('id', Agent::whereNotNull('user_id')->select('user_id'))
            ->orderBy('nom')->get()
            // Le compte technique n'est pas un employé.
            ->reject(fn (User $u) => $u->hasRole('super_admin'))->values();
    }

    /**
     * Ouvre une fiche pour chaque compte du personnel. La catégorie se déduit
     * du rôle : c'est une proposition, à corriger au besoin.
     */
    public function importerComptes(): int
    {
        $categories = CategorieAgent::pluck('id', 'code');

        return DB::transaction(fn () => $this->comptesSansFiche()->each(function (User $u) use ($categories) {
            $role = $u->roles->pluck('name')->first(fn ($r) => isset(self::ROLES[$r]));
            $matricule = $u->matricule && ! Agent::where('matricule', $u->matricule)->exists() ? $u->matricule : $this->matricule();
            Agent::create([
                'establishment_id' => $u->establishment_id, 'user_id' => $u->id, 'matricule' => $matricule,
                'nom' => $u->nom, 'prenom' => $u->prenom, 'telephone' => $u->telephone, 'email' => $u->email,
                'fonction' => $u->specialite, 'categorie_agent_id' => $role ? ($categories[self::ROLES[$role]] ?? null) : null,
            ]);
        })->count());
    }

    /** Congés annuels de l'année : acquis, pris, restants. */
    public function conges(Agent $agent, ?int $annee = null): object
    {
        $annee ??= now()->year;
        $acquis = (int) app(ParametreService::class)->lire('personnel_conge_annuel', self::CONGE_ANNUEL);
        // L'année de l'embauche, au prorata des mois faits.
        if ($agent->date_embauche && $agent->date_embauche->year === $annee) {
            $acquis = (int) floor($acquis * (13 - $agent->date_embauche->month) / 12);
        } elseif ($agent->date_embauche && $agent->date_embauche->year > $annee) {
            $acquis = 0;
        }
        $pris = (int) $agent->absences()->where('type', 'annuel')->where('statut', 'approuvee')->whereYear('du', $annee)->sum('jours');

        return (object) ['acquis' => $acquis, 'pris' => $pris, 'reste' => $acquis - $pris];
    }

    public function demanderAbsence(Agent $agent, string $type, string $du, string $au, ?string $motif, bool $accordee = false): AbsenceAgent
    {
        $debut = Carbon::parse($du);
        $fin = Carbon::parse($au);
        $jours = PaieService::joursOuvrables($debut, $fin);
        if ($jours === 0) {
            throw new \RuntimeException('Cette période ne compte aucun jour ouvrable.');
        }
        $chevauche = $agent->absences()->where('statut', '<>', 'refusee')->where('du', '<=', $fin->toDateString())->where('au', '>=', $debut->toDateString())->first();
        if ($chevauche) {
            throw new \RuntimeException('Une absence couvre déjà ces jours : du '.$chevauche->du->format('d/m/Y').' au '.$chevauche->au->format('d/m/Y').'.');
        }

        return AbsenceAgent::create([
            'agent_id' => $agent->id, 'type' => $type, 'du' => $debut, 'au' => $fin, 'jours' => $jours, 'motif' => $motif,
            'statut' => $accordee ? 'approuvee' : 'demandee', 'demande_par' => auth()->id(),
            'decide_par' => $accordee ? auth()->id() : null, 'decide_le' => $accordee ? now() : null,
        ]);
    }

    /** Contrats en cours qui finissent bientôt, ou finis sans avoir été renouvelés. */
    public function contratsAFinir(): Collection
    {
        return ContratAgent::with('agent.categorie')
            ->whereHas('agent', fn ($q) => $q->where('statut', 'actif'))
            ->whereNotNull('date_fin')->where('date_fin', '<=', today()->addDays(self::ALERTE_CONTRAT))
            ->whereNotExists(fn ($q) => $q->from('contrats_agent AS c2')->whereColumn('c2.agent_id', 'contrats_agent.agent_id')
                ->where(fn ($w) => $w->whereNull('c2.date_fin')->orWhereColumn('c2.date_fin', '>', 'contrats_agent.date_fin')))
            ->orderBy('date_fin')->get();
    }

    /** @return array{total: int, actifs: int, absents: int, a_decider: int} */
    public function effectifs(): array
    {
        return [
            'total' => Agent::where('statut', '<>', 'sorti')->count(),
            'actifs' => Agent::where('statut', 'actif')->count(),
            'absents' => AbsenceAgent::where('statut', 'approuvee')->where('du', '<=', today())->where('au', '>=', today())->distinct()->count('agent_id'),
            'a_decider' => AbsenceAgent::where('statut', 'demandee')->count(),
        ];
    }
}
