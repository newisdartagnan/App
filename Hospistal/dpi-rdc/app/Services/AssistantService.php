<?php

namespace App\Services;

use App\Models\ExamenLaboratoire;
use App\Models\Lit;
use App\Models\Medicament;
use App\Models\Paiement;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\StockMedicament;
use App\Models\User;
use App\Models\Visit;
use App\Support\Menu;
use Illuminate\Support\Collection;

/**
 * L'assistant intégré.
 *
 * Il ne sort jamais du serveur de l'établissement : pas de modèle distant,
 * pas d'appel réseau. Il comprend une question écrite en français par des
 * règles (mots-clés, sans accents) et répond à partir de ce que l'application
 * sait déjà :
 *
 *  - le repérage : où se trouve un écran, comment faire une opération ;
 *  - les chiffres du jour : consultations, urgences, lits, tâches, recette ;
 *  - un patient : par nom ou numéro de dossier ;
 *  - le stock : quantité d'un produit, ruptures, péremptions ;
 *  - une aide au diagnostic à partir des signes décrits.
 *
 * Chaque réponse respecte les droits de l'agent : il n'apprend rien qu'il
 * ne pourrait voir en ouvrant lui-même l'écran.
 */
class AssistantService
{
    public function __construct(private readonly AideCliniqueService $clinique) {}

    /**
     * @return array{texte: string, liens: array<int, array{0: string, 1: string}>, lignes: array<int, string>, type: string}
     */
    public function repondre(User $user, string $question): array
    {
        $q = AideCliniqueService::normaliser($question);

        if ($q === '' || preg_match('/^(bonjour|bonsoir|salut|aide|help|que sais tu faire|qui es tu)\b/', $q)) {
            return $this->presentation();
        }

        return $this->patient($user, $question, $q)
            ?? $this->diagnostic($user, $question, $q)
            ?? $this->stock($user, $q)
            ?? $this->chiffres($user, $q)
            ?? $this->reperage($user, $q)
            ?? $this->incompris();
    }

    private function presentation(): array
    {
        return $this->reponse('Je suis l\'assistant de l\'application. Je fonctionne entièrement sur le serveur de l\'établissement, sans Internet. Vous pouvez me demander, par exemple :', [
            '« Où enregistrer un nouveau patient ? » — je vous indique l\'écran',
            '« Combien de lits libres ? », « combien de consultations aujourd\'hui ? »',
            '« Patient KABONGO » ou « dossier PAT-2026-000001 »',
            '« Y a-t-il du paracétamol pour enfant ? », « ruptures », « produits périmés »',
            '« Fièvre, frissons et céphalées » — je propose des diagnostics à vérifier',
        ], [], 'presentation');
    }

    private function patient(User $user, string $brut, string $q): ?array
    {
        $numero = null;
        if (preg_match('/\b([A-Z0-9]{2,}-\d{4}-\d{3,})\b/i', $brut, $m)) {
            $numero = strtoupper($m[1]);
        }
        if (! $numero && ! preg_match('/^(patient|dossier|cherche|chercher|trouve|trouver|retrouver)\s+(le |la |du |de )?(patient |dossier )?(.{2,})$/', $q, $m)) {
            return null;
        }
        if (! ($user->can('patient.view') || $user->hasAnyRole(['super_admin', 'directeur']))) {
            return $this->reponse('Votre rôle ne permet pas de consulter les dossiers des patients.', [], [], 'refus');
        }

        $terme = $numero ?? trim($m[4]);
        $like = '%'.mb_strtolower($terme).'%';
        $patients = Patient::query()
            ->where(fn ($w) => $w->whereRaw('LOWER(nom) LIKE ?', [$like])
                ->orWhereRaw('LOWER(prenom) LIKE ?', [$like])
                ->orWhereRaw("LOWER(nom || ' ' || prenom) LIKE ?", [$like])
                ->orWhereRaw('LOWER(dossier_number) LIKE ?', [$like]))
            ->where(fn ($w) => $w->where('merge_status', '!=', 'merged')->orWhereNull('merge_status'))
            ->orderBy('nom')->limit(6)->get();

        if ($patients->isEmpty()) {
            return $this->reponse("Aucun patient ne correspond à « {$terme} ».", [], [['Enregistrer un nouveau patient', route('patients.create')]], 'patient');
        }

        return $this->reponse(
            $patients->count() === 1 ? 'J\'ai trouvé ce dossier :' : "J'ai trouvé {$patients->count()} dossiers :",
            [],
            $patients->map(fn ($p) => [$p->nom_complet.' — '.$p->dossier_number.' ('.$p->libelleAge().')', route('patients.show', $p)])->all(),
            'patient'
        );
    }

    private function diagnostic(User $user, string $brut, string $q): ?array
    {
        $demande = preg_match('/\b(diagnostic|diagnostics|symptome|symptomes|signe|signes|evoque|penser|suspecter)\b/', $q);
        $suggestions = $this->clinique->suggererDiagnostics($brut);
        if (! $demande && $suggestions->isEmpty()) {
            return null;
        }
        if (! $demande && $suggestions->first()['score'] < 0.4) {
            return null;
        }
        if (! ($user->can('consultation.view') || $user->can('soin.execute') || $user->hasAnyRole(['super_admin', 'directeur']))) {
            return $this->reponse('L\'aide au diagnostic est réservée au personnel soignant.', [], [], 'refus');
        }
        if ($suggestions->isEmpty()) {
            return $this->reponse('Décrivez les signes du patient (par exemple : « fièvre, toux, dyspnée ») et je proposerai des diagnostics à vérifier.', [], [], 'diagnostic');
        }

        $lignes = $suggestions->map(fn ($s) => sprintf(
            '%s%s (%s) — signes retrouvés : %s. À faire : %s.',
            $s['alerte'] ? '⚠️ ' : '', $s['libelle'], $s['code'], implode(', ', $s['signes']), $s['examens']
        ))->all();
        if ($suggestions->contains('alerte', true)) {
            $lignes[] = '⚠️ Maladie à déclaration immédiate évoquée : isoler le patient et prévenir le responsable de la surveillance.';
        }
        $lignes[] = 'Ces propositions sont des pistes, pas un diagnostic : l\'examen clinique et les résultats tranchent.';

        return $this->reponse('Diagnostics à envisager, du plus au moins probable :', $lignes, [], 'diagnostic');
    }

    private function stock(User $user, string $q): ?array
    {
        $rupture = preg_match('/\b(rupture|ruptures|manque|manquent|epuise)\b/', $q);
        $perime = preg_match('/\b(perime|perimes|peremption|expire|expirent)\b/', $q);
        $produit = preg_match('/\bstock\s+(de |du |des |d )?(.{3,})$/', $q, $m) ? trim($m[2]) : null;
        // « Y a-t-il du paracétamol ? », « avez-vous de l'amoxicilline
        // sirop ? » : un produit du catalogue nommé dans la question suffit.
        $nommes = $produit ? collect() : $this->produitsNommes($q);
        if (! $rupture && ! $perime && ! $produit && $nommes->isEmpty()) {
            return null;
        }
        if (! ($user->can('stock.view') || $user->can('depot.manage') || $user->can('dispensation.execute') || $user->hasAnyRole(['super_admin', 'directeur']))) {
            return $this->reponse('Votre rôle ne permet pas de consulter le stock.', [], [], 'refus');
        }

        if ($perime) {
            $lots = StockMedicament::with(['medicament', 'officine'])->where('quantite_disponible', '>', 0)
                ->whereNotNull('date_peremption')->whereDate('date_peremption', '<=', now()->addDays(90))
                ->orderBy('date_peremption')->limit(15)->get();

            return $this->reponse($lots->isEmpty() ? 'Aucun lot périmé ni à péremption proche (90 jours).' : 'Lots périmés ou qui périment sous 90 jours :',
                $lots->map(fn ($l) => ($l->date_peremption->isPast() ? '⛔ ' : '⏳ ').$l->medicament?->denomination_commune.' — lot '.($l->lot ?? '—').' — '.($l->quantite_disponible + 0).' — '.$l->date_peremption->format('d/m/Y').' ('.($l->officine?->nom ?? '—').')')->all(),
                $this->lienSi('grand-depot.destructions', 'Périmés et destructions'), 'stock');
        }

        if ($rupture) {
            $enStock = StockMedicament::where('quantite_disponible', '>', 0)->distinct()->pluck('medicament_id');
            $ruptures = Medicament::where('est_actif', true)->whereNotIn('id', $enStock)->orderBy('denomination_commune')->limit(20)->pluck('denomination_commune');

            return $this->reponse($ruptures->isEmpty() ? 'Aucun produit actif n\'est en rupture.' : 'Produits actifs sans aucun stock :', $ruptures->all(),
                $this->lienSi('grand-depot.tableau', 'Tableau du grand dépôt'), 'stock');
        }

        // Comparaison sans accents ni majuscules : « paracetamol » trouve
        // « Paracétamol ».
        if ($produit) {
            $mots = array_values(array_filter(explode(' ', $produit), fn ($w) => strlen($w) >= 3 && ! in_array($w, self::MOTS_PEDIATRIQUES, true)));
            $medicaments = Medicament::orderBy('denomination_commune')->get()
                ->filter(function ($m) use ($mots) {
                    $nom = AideCliniqueService::normaliser($m->denomination_commune.' '.($m->nom_commercial ?? ''));

                    return collect($mots)->contains(fn ($mot) => str_contains($nom, $mot));
                })->values();
        } else {
            $medicaments = $nommes;
        }
        if ($medicaments->isEmpty()) {
            return $this->reponse("Aucun produit ne correspond à « {$produit} ».", [], $this->lienSi('pharmacie.medicaments', 'Catalogue des produits'), 'stock');
        }

        $nomProduit = mb_strtolower(trim($medicaments->first()->denomination_commune));
        // « du paracétamol », « de l'amoxicilline »
        $duProduit = (preg_match('/^[aeiouyhâàéèêîïôûœ]/u', $nomProduit) ? "de l'" : 'du ').$nomProduit;
        $stockDe = function ($m) {
            $parOfficine = StockMedicament::with('officine')->where('medicament_id', $m->id)->where('quantite_disponible', '>', 0)->get()
                ->groupBy(fn ($s) => $s->officine?->nom ?? 'Sans officine')->map(fn ($g) => $g->sum('quantite_disponible') + 0);

            return ['total' => $parOfficine->sum(), 'detail' => $parOfficine->map(fn ($n, $o) => "$o : $n")->implode(', ')];
        };
        $ligne = function ($m) use ($stockDe) {
            $st = $stockDe($m);

            return $this->libelleProduit($m).' : '.($st['total'] > 0 ? $st['total'].' en stock ('.$st['detail'].')' : 'aucun stock');
        };
        $lien = $this->lienSi('grand-depot.tableau', 'Tableau du grand dépôt');

        // Une forme pour enfant demandée : sirop, suspension, suppositoire,
        // sachet, gouttes, ou un dosage pédiatrique.
        if (preg_match('/\b('.implode('|', self::MOTS_PEDIATRIQUES).')\b/', $q)) {
            $pediatriques = $medicaments->filter(fn ($m) => $this->estPediatrique($m))->values();
            $disponibles = $pediatriques->filter(fn ($m) => $stockDe($m)['total'] > 0)->values();
            if ($disponibles->isNotEmpty()) {
                return $this->reponse("Oui, il y a {$duProduit} sous une forme pour enfant :", $disponibles->map($ligne)->all(), $lien, 'stock');
            }
            $autres = $medicaments->reject(fn ($m) => $this->estPediatrique($m))->filter(fn ($m) => $stockDe($m)['total'] > 0)->values();
            $texte = $pediatriques->isEmpty()
                ? "Non : le catalogue ne contient aucune forme pour enfant {$duProduit} (sirop, suspension, suppositoire, sachet, gouttes)."
                : "Non : la forme pour enfant {$duProduit} est en rupture de stock.";
            $lignes = $pediatriques->map($ligne)->all();
            if ($autres->isNotEmpty()) {
                $lignes[] = 'Autres formes disponibles (à adapter au poids de l\'enfant, sur avis médical) :';
                $lignes = array_merge($lignes, $autres->map($ligne)->all());
            }

            return $this->reponse($texte, $lignes, $lien, 'stock');
        }

        $enStock = $medicaments->filter(fn ($m) => $stockDe($m)['total'] > 0);
        $texte = $enStock->isNotEmpty() ? "Oui, il y a {$duProduit} en stock :" : "Non, il n'y a plus {$duProduit} en stock.";

        return $this->reponse($produit ? 'Stock disponible :' : $texte, $medicaments->take(8)->map($ligne)->all(), $lien, 'stock');
    }

    /** Mots qui signalent une forme pédiatrique demandée. */
    public const MOTS_PEDIATRIQUES = ['enfant', 'enfants', 'pediatrique', 'pediatriques', 'nourrisson', 'nourrissons', 'bebe', 'bebes', 'bambin'];

    private function estPediatrique(Medicament $m): bool
    {
        $nom = AideCliniqueService::normaliser($m->denomination_commune.' '.($m->nom_commercial ?? '').' '.($m->dosage ?? ''));
        if (in_array($m->forme, ['sirop', 'suppositoire', 'sachet'], true)
            || preg_match('/\b(enfant|pediatrique|nourrisson|bebe|sirop|suspension|goutte|gouttes|sachet|suppositoire)\b/', $nom)) {
            return true;
        }
        // Dosage pédiatrique usuel : 250 mg ou moins par unité, ou « / 5 ml ».
        if (preg_match('/(\d+)\s*mg/', $nom, $d) && (int) $d[1] <= 250) {
            return true;
        }

        return (bool) preg_match('/5\s*ml/', $nom);
    }

    private function libelleProduit(Medicament $m): string
    {
        $formes = ['comprime' => 'comprimé', 'gelule' => 'gélule', 'sirop' => 'sirop', 'injectable' => 'injectable', 'pommade' => 'pommade',
            'creme' => 'crème', 'suppositoire' => 'suppositoire', 'collyre' => 'collyre', 'sachet' => 'sachet', 'autre' => ''];

        return trim($m->denomination_commune.' '.$m->dosage.' '.($formes[$m->forme] ?? ''));
    }

    /**
     * Produits du catalogue nommés dans la question : la dénomination
     * commune (premier mot significatif) ou le nom commercial y figure.
     */
    private function produitsNommes(string $q): \Illuminate\Support\Collection
    {
        $mots = array_filter(explode(' ', $q), fn ($w) => strlen($w) >= 5);
        if ($mots === []) {
            return collect();
        }

        return Medicament::where('est_actif', true)->orderBy('denomination_commune')->get()
            ->filter(function ($m) use ($mots) {
                $cles = array_filter(array_merge(
                    explode(' ', AideCliniqueService::normaliser($m->denomination_commune)),
                    explode(' ', AideCliniqueService::normaliser((string) $m->nom_commercial))
                ), fn ($w) => strlen($w) >= 5);

                return array_intersect($mots, $cles) !== [];
            })->values();
    }

    private function chiffres(User $user, string $q): ?array
    {
        if (! preg_match('/\b(combien|nombre|total|quel est le|quels sont|y a t il|reste t il)\b/', $q)) {
            return null;
        }
        $lignes = [];
        $aujourdhui = today();
        $admin = $user->hasAnyRole(['super_admin', 'directeur']);

        if (preg_match('/\blit|lits\b/', $q)) {
            $libres = Lit::where('is_active', true)->where('statut', 'libre')->count();
            $occupes = Lit::where('is_active', true)->where('statut', 'occupe')->count();
            $lignes[] = "{$libres} lit(s) libre(s), {$occupes} occupé(s) sur ".Lit::where('is_active', true)->count().'.';
        }
        if (preg_match('/\bconsultation/', $q)) {
            $lignes[] = Visit::whereDate('date_entree', $aujourdhui)->where('type', 'consultation_externe')->count().' consultation(s) externe(s) aujourd\'hui.';
        }
        if (preg_match('/\burgence/', $q)) {
            $lignes[] = Visit::whereDate('date_entree', $aujourdhui)->where('type', 'urgence')->count().' patient(s) aux urgences aujourd\'hui.';
        }
        if (preg_match('/\b(hospitalise|hospitalises|hospitalisation|admis)\b/', $q)) {
            $lignes[] = Visit::where('type', 'hospitalisation')->whereIn('statut', ['en_attente', 'en_cours'])->count().' patient(s) hospitalisé(s) en ce moment.';
        }
        if (preg_match('/\bpatient/', $q) && $lignes === []) {
            $lignes[] = Patient::whereDate('created_at', $aujourdhui)->count().' nouveau(x) patient(s) enregistré(s) aujourd\'hui, '.Patient::count().' dossiers au total.';
        }
        if (preg_match('/\b(examen|examens|labo|laboratoire)\b/', $q)) {
            $lignes[] = ExamenLaboratoire::whereIn('statut', TacheService::EXAMEN_EN_ATTENTE)->count().' examen(s) en attente de résultat.';
        }
        if (preg_match('/\b(ordonnance|ordonnances|prescription|prescriptions)\b/', $q)) {
            $lignes[] = Prescription::whereIn('statut', ['en_attente', 'partiellement_dispensee'])->count().' ordonnance(s) en attente de distribution.';
        }
        if (preg_match('/\b(tache|taches)\b/', $q)) {
            $taches = app(TacheService::class);
            $lignes[] = 'Vous avez '.$taches->total($taches->pour($user)).' tâche(s) en attente.';
        }
        if (preg_match('/\b(recette|recettes|encaisse|encaissement|argent|caisse)\b/', $q)) {
            if ($admin || $user->can('rapport.financier.view') || $user->can('finance.view')) {
                $lignes[] = 'Recette du jour : '.app(DeviseService::class)->formater((float) Paiement::whereDate('date_paiement', $aujourdhui)->sum('montant_cdf'), 'CDF').'.';
            } else {
                $lignes[] = 'La recette n\'est visible que de la direction et de la facturation.';
            }
        }

        return $lignes === [] ? null : $this->reponse('Voici les chiffres :', $lignes, [], 'chiffres');
    }

    /** Le repérage : quels écrans répondent à la question, parmi ceux de l'agent. */
    private function reperage(User $user, string $q): ?array
    {
        $vides = ['ou', 'comment', 'je', 'veux', 'voudrais', 'faire', 'trouver', 'aller', 'le', 'la', 'les', 'un', 'une', 'des', 'de', 'du', 'd', 'l', 'a', 'pour', 'est', 'sont', 'mon', 'ma', 'mes', 'page', 'ecran', 'menu', 'puis', 'on', 'il', 'faut', 'dans', 'en', 'et', 'que', 'qui', 'quoi', 'se', 'sur'];
        $mots = array_values(array_filter(explode(' ', $q), fn ($w) => strlen($w) >= 3 && ! in_array($w, $vides, true)));
        if ($mots === []) {
            return null;
        }
        $racine = fn ($w) => preg_replace('/(ements|ement|ations|ation|eurs|eur|ees|es|e|s|x)$/', '', $w);
        $mots = array_map($racine, $mots);

        $resultats = collect(Menu::definition())->flatMap(function ($rubrique, $cle) use ($mots, $racine, $user) {
            return collect($rubrique['liens'])->map(function ($l) use ($mots, $racine, $rubrique, $user) {
                $texte = array_map($racine, explode(' ', AideCliniqueService::normaliser($l[0].' '.$l[3].' '.$l[4])));
                $score = count(array_intersect($mots, $texte));

                return ['score' => $score, 'libelle' => $l[0], 'rubrique' => $rubrique['libelle'], 'route' => $l[1], 'params' => $l[2],
                    'description' => $l[3], 'autorise' => Menu::autorise($user, $l) && \Illuminate\Support\Facades\Route::has($l[1])];
            });
        })->filter(fn ($r) => $r['score'] > 0)->sortByDesc('score')->values();

        if ($resultats->isEmpty()) {
            return null;
        }
        $accessibles = $resultats->where('autorise', true)->take(3);
        if ($accessibles->isEmpty()) {
            $r = $resultats->first();

            return $this->reponse("Cela se fait dans « {$r['rubrique']} › {$r['libelle']} », mais votre rôle n'y donne pas accès. Demandez à l'administrateur si vous en avez besoin.", [], [], 'reperage');
        }

        return $this->reponse('Voici où le faire :', $accessibles->map(fn ($r) => "{$r['rubrique']} › {$r['libelle']} — {$r['description']}")->all(),
            $accessibles->map(fn ($r) => [$r['libelle'], route($r['route'], $r['params'])])->all(), 'reperage');
    }

    private function incompris(): array
    {
        return $this->reponse('Je n\'ai pas compris. Essayez avec d\'autres mots, par exemple « où facturer un patient ? », « stock d\'amoxicilline » ou « combien de lits libres ? ».', [], [], 'incompris');
    }

    /** @return array<int, array{0: string, 1: string}> */
    private function lienSi(string $route, string $libelle): array
    {
        $lien = collect(Menu::definition())->flatMap(fn ($r) => $r['liens'])->first(fn ($l) => $l[1] === $route);

        return $lien && \Illuminate\Support\Facades\Route::has($route) && Menu::autorise(auth()->user(), $lien)
            ? [[$libelle, route($route)]] : [];
    }

    private function reponse(string $texte, array $lignes, array $liens, string $type): array
    {
        return ['texte' => $texte, 'lignes' => array_values($lignes), 'liens' => array_values($liens), 'type' => $type];
    }
}
