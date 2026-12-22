<?php

namespace App\Http\Controllers\RendezVous;

use App\Enums\StatutRendezVous;
use App\Http\Controllers\Controller;
use App\Models\CertificatMedical;
use App\Models\DemandeConsultation;
use App\Models\DemandeDuJour;
use App\Models\Ordonnance;
use App\Models\Paiement;
use App\Models\RendezVous;
use App\Services\Dossier\DocumentCertificat;
use App\Services\Dossier\ResumeService;
use App\Services\Paiement\PaiementRefuse;
use App\Services\RendezVous\Affichage;
use App\Services\RendezVous\ConsultationDuJourService;
use App\Services\RendezVous\CreneauxService;
use App\Services\RendezVous\DemandeConsultationService;
use App\Services\RendezVous\ReservationRefusee;
use App\Services\RendezVous\ReservationService;
use App\Services\Teleconsultation\AccesConsultation;
use App\Services\Teleconsultation\ConfirmationAppel;
use App\Support\Montant;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** « Mes rendez-vous » : liste, détail, annulation et report (RDV-07, RG-04). */
class MesRendezVousController extends Controller
{
    use ControleDuPatient;

    public function index(Request $request, ReservationService $service, ConsultationDuJourService $duJour): Response
    {
        $patient = $request->user();
        // Les attentes échues apparaissent tout de suite comme expirées, sans attendre la tâche planifiée.
        $service->expirerAttentesEchues(null, $patient->id);
        $duJour->expirerEchues($patient->id);

        $rendezVous = RendezVous::where('patient_id', $patient->id)
            ->with(['medecin.user', 'typeConsultation'])
            ->orderByDesc('debut')
            ->get()
            ->map(fn (RendezVous $rdv) => Affichage::resume($rdv));

        return Inertia::render('RendezVous/MesRendezVous', [
            'aVenir' => $rendezVous->where('a_venir', true)->reverse()->values(),
            'passes' => $rendezVous->where('a_venir', false)->values(),
            'demandesOuvertes' => DemandeConsultation::where('patient_id', $patient->id)
                ->where('statut', 'ouverte')
                ->latest()
                ->get()
                ->map(fn (DemandeConsultation $d) => [
                    'id' => $d->id,
                    'motif' => $d->motif,
                    'creee' => Affichage::jour($d->created_at),
                ]),
            // Consultation du jour en attente de la réponse d'un médecin de garde.
            'demandesDuJour' => DemandeDuJour::where('patient_id', $patient->id)
                ->where('statut', DemandeDuJour::EN_ATTENTE)
                ->with('typeConsultation')
                ->latest()
                ->get()
                ->map(fn (DemandeDuJour $d) => [
                    'id' => $d->id,
                    'au_plus_tard' => Affichage::heure($d->au_plus_tard),
                    'mode_libelle' => $d->mode->libelle(),
                    'type' => $d->typeConsultation->nom,
                ]),
        ]);
    }

    public function voir(Request $request, RendezVous $rendezVous, ReservationService $service): Response
    {
        $this->assurerProprietaire($request, $rendezVous);
        $service->expirerAttentesEchues(null, $rendezVous->patient_id);

        $rdv = $rendezVous->fresh(['medecin.user', 'typeConsultation', 'demande.piecesJointes']);
        $maintenant = CarbonImmutable::now();
        $confirme = $rdv->statut === StatutRendezVous::Confirme;
        $enAttente = $rdv->statut === StatutRendezVous::EnAttentePaiement;
        $avantDebut = $maintenant < $rdv->debut;
        $tardif = $service->estTardif($rdv, $maintenant);
        $reportsEpuises = $rdv->reports >= (int) config('doc-and-i.rendez_vous.reports_max');

        return Inertia::render('RendezVous/Detail', [
            'rendezVous' => [
                ...Affichage::resume($rdv),
                'duree_minutes' => $rdv->typeConsultation->duree_minutes,
                'prix' => Affichage::montant($rdv->prix, $rdv->devise),
                'secondes_restantes' => $enAttente ? max(0, $rdv->expire_le->getTimestamp() - $maintenant->getTimestamp()) : null,
                'taux_remboursement' => $rdv->taux_remboursement,
                'motif_annulation' => $rdv->motif_annulation,
                'reports' => $rdv->reports,
            ],
            'demande' => [
                'id' => $rdv->demande->id,
                'motif' => $rdv->demande->motif,
                'symptomes' => $rdv->demande->symptomes,
                'depuis' => DemandeConsultationService::DUREES[$rdv->demande->depuis] ?? null,
                'pieces' => $rdv->demande->piecesJointes->map(fn ($p) => ['id' => $p->id, 'nom' => $p->nom_original])->values(),
                'peut_reserver' => $rdv->demande->statut === 'ouverte',
            ],
            'actions' => [
                'annuler' => $enAttente || ($confirme && $avantDebut),
                // Ce que rapporterait une annulation maintenant (RG-04).
                'taux_si_annulation' => $confirme && $avantDebut ? $service->tauxSiAnnulation($rdv, $maintenant) : null,
                'reporter' => $confirme && $avantDebut && ! $reportsEpuises
                    && (! $tardif || $rdv->reports_tardifs < (int) config('doc-and-i.rendez_vous.reports_max_tardifs')),
                'report_tardif' => $confirme && $avantDebut && $tardif,
                'reports_epuises' => $confirme && $avantDebut && $reportsEpuises,
                'payer' => $enAttente && $rdv->expire_le > $maintenant,
                // TLC-01 : la salle est ouverte 10 minutes avant et jusqu'à une heure après la fin.
                'rejoindre' => $confirme && ! $rdv->sansAppelVideo() && app(AccesConsultation::class)->dansLaFenetre($rdv, $maintenant),
                // Au téléphone : le patient attend l'appel et peut signaler l'absence du médecin.
                'suivre_appel' => $confirme && $rdv->estParTelephone() && app(AccesConsultation::class)->dansLaFenetre($rdv, $maintenant),
                // À domicile : le patient attend le médecin et peut signaler qu'il n'est pas venu.
                'suivre_visite' => $confirme && $rdv->estADomicile() && app(AccesConsultation::class)->dansLaFenetre($rdv, $maintenant),
            ],
            // À domicile : où le médecin viendra (données du patient lui-même) et la part du déplacement dans le prix.
            'domicile' => $rdv->estADomicile() ? [
                'commune' => $rdv->domicile_commune,
                'adresse' => $rdv->domicile_adresse,
                'repere' => $rdv->domicile_repere,
                'frais' => Affichage::montant((string) $rdv->frais_deplacement, $rdv->devise),
            ] : null,
            // Au téléphone, consultation terminée : « j'ai bien été appelé » (une fois, dans le délai).
            'confirmationAppel' => ConfirmationAppel::pourLePatient($rdv),
            // Le numéro sur lequel le médecin appellera (celui du compte, vérifié par SMS).
            'telephone' => $rdv->estParTelephone() ? $request->user()->telephone : null,
            // Après la consultation : résumé du médecin et documents émis pour CE rendez-vous.
            'apres' => [
                'resumes' => ResumeService::duRdv($rdv),
                'ordonnances' => Ordonnance::where('rendez_vous_id', $rdv->id)->orderBy('signee_le')->orderBy('numero')->get()
                    ->map(fn (Ordonnance $o) => ['id' => $o->id, 'numero' => $o->numero])->values(),
                'certificats' => CertificatMedical::where('rendez_vous_id', $rdv->id)->orderBy('signee_le')->orderBy('numero')->get()
                    ->map(fn (CertificatMedical $c) => ['id' => $c->id, 'numero' => $c->numero, 'type' => CertificatMedical::TYPES[$c->type], 'periode' => DocumentCertificat::periode($c)])->values(),
            ],
            // PAY-05, RG-04/05 : paiements du rendez-vous et état des remboursements.
            'paiements' => Paiement::where('rendez_vous_id', $rdv->id)
                ->with(['facture', 'remboursements'])
                ->orderBy('created_at')
                ->get()
                ->map(fn (Paiement $p) => [
                    'id' => $p->id,
                    'statut' => $p->statut->value,
                    'statut_libelle' => $p->statut->libelle(),
                    'en_cours' => $p->statut->estEnCours(),
                    'montant' => Montant::afficher((string) $p->montant, $p->devise),
                    'facture' => $p->facture ? ['id' => $p->facture->id, 'numero' => $p->facture->numero] : null,
                    'remboursements' => $p->remboursements->map(fn ($r) => [
                        'montant' => Montant::afficher((string) $r->montant, $r->devise),
                        'statut' => $r->statut->libelle(),
                        'motif' => $r->motif->libelle(),
                    ])->values(),
                ]),
        ]);
    }

    public function annuler(Request $request, RendezVous $rendezVous, ReservationService $service): RedirectResponse
    {
        $this->assurerProprietaire($request, $rendezVous);

        $donnees = $request->validate(['motif' => ['nullable', 'string', 'max:255']], [
            'motif.max' => 'Le motif est trop long : 255 caractères au plus.',
        ]);

        try {
            $rdv = $service->annulerParPatient($rendezVous, $donnees['motif'] ?? null);
        } catch (ReservationRefusee|PaiementRefuse $e) {
            // Refus métier (y compris de la demande de remboursement) : rien
            // n'est annulé, le patient lit le message ; jamais d'erreur 500.
            return back()->withErrors(['annulation' => $e->getMessage()]);
        }

        $message = match ($rdv->taux_remboursement) {
            null => 'Votre réservation est annulée.',
            0 => 'Votre rendez-vous est annulé. À moins de 2 heures du début, il n\'est pas remboursé.',
            100 => 'Votre rendez-vous est annulé. Il vous sera remboursé en entier.',
            default => "Votre rendez-vous est annulé. {$rdv->taux_remboursement} % du prix vous sera remboursé.",
        };

        return redirect()->route('rdv.voir', $rdv)->with('succes', $message);
    }

    public function report(Request $request, RendezVous $rendezVous, CreneauxService $creneaux, ReservationService $service): Response|RedirectResponse
    {
        $this->assurerProprietaire($request, $rendezVous);
        $rdv = $rendezVous->load(['medecin.user', 'typeConsultation']);

        if ($rdv->statut !== StatutRendezVous::Confirme || CarbonImmutable::now() >= $rdv->debut) {
            return redirect()->route('rdv.voir', $rdv)->withErrors(['creneau' => 'Seul un rendez-vous confirmé, pas encore commencé, peut être déplacé.']);
        }

        // À domicile : seulement les heures qui laissent le temps du trajet.
        $liste = array_values(array_filter(
            $creneaux->creneaux($rdv->medecin, $rdv->typeConsultation, $rdv->id, $rdv->estADomicile()),
            fn (CarbonImmutable $debut) => $debut->getTimestamp() !== $rdv->debut->getTimestamp()
        ));

        return Inertia::render('RendezVous/Report', [
            'rendezVous' => Affichage::resume($rdv),
            'jours' => Affichage::parJour(array_map(fn ($debut) => ['debut' => $debut, 'medecin' => $rdv->medecin], $liste)),
            'tardif' => $service->estTardif($rdv, CarbonImmutable::now()),
        ]);
    }

    public function reporter(Request $request, RendezVous $rendezVous, ReservationService $service): RedirectResponse
    {
        $this->assurerProprietaire($request, $rendezVous);

        $donnees = $request->validate(['debut' => ['required', 'date']], [
            'debut.required' => 'Choisissez un créneau.',
            'debut.date' => 'Choisissez un créneau.',
        ]);

        try {
            $rdv = $service->reporter($rendezVous, CarbonImmutable::parse($donnees['debut']));
        } catch (ReservationRefusee $e) {
            return back()->withErrors(['creneau' => $e->getMessage()]);
        }

        return redirect()->route('rdv.voir', $rdv)
            ->with('succes', 'Votre rendez-vous est déplacé au '.lcfirst(Affichage::dateHeure($rdv->debut)).'.');
    }
}
