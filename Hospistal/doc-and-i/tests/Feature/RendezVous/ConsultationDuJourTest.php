<?php

namespace Tests\Feature\RendezVous;

use App\Enums\ModeConsultation;
use App\Enums\StatutPaiement;
use App\Enums\StatutRendezVous;
use App\Models\AbsenceMedecin;
use App\Models\DemandeConsultation;
use App\Models\DemandeDuJour;
use App\Models\Medecin;
use App\Models\RendezVous;
use App\Models\Specialite;
use App\Models\TypeConsultation;
use App\Models\User;
use App\Services\RendezVous\ReservationService;
use App\Sms\EnvoyeurSms;
use Database\Seeders\RolesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\EnvoyeurSmsFactice;
use Tests\Support\ParcoursPaiement;
use Tests\Support\ParcoursRendezVous;
use Tests\Support\PersonnelDeTest;
use Tests\TestCase;

/**
 * Consultation du jour, non programmée (demande à la volée) : le patient qui
 * doit consulter aujourd'hui (certificat pour un voyage, un visa…) demande une
 * consultation en vidéo ou au téléphone, « au plus tard dans 1, 2 ou 4 heures ».
 * Les médecins de garde de la spécialité sont prévenus par SMS ; le premier qui
 * accepte fixe l'heure, hors de ses plages ; le patient paie comme pour un
 * rendez-vous (RG-01). Personne n'accepte à temps : la demande expire, le
 * patient n'a rien payé.
 *
 * Maintenant : lundi 7 décembre 2026, 10:00 à Kinshasa.
 */
class ConsultationDuJourTest extends TestCase
{
    use ParcoursPaiement, ParcoursRendezVous, PersonnelDeTest, RefreshDatabase;

    private EnvoyeurSmsFactice $sms;

    private User $patient;

    private DemandeConsultation $demande;

    private TypeConsultation $type;

    /** De garde jusqu'à 18:00, de la spécialité du type. */
    private Medecin $garde;

    /** Même spécialité, pas de garde. */
    private Medecin $autre;

    /** Autre spécialité, de garde. */
    private Medecin $pediatre;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->voyagerAuLundi('10:00');
        $this->app->instance(EnvoyeurSms::class, $this->sms = new EnvoyeurSmsFactice);

        $this->garde = $this->medecin([], null, ['garde_jusqu_a' => $this->lundi('18:00')]);
        $this->activer($this->garde->user);
        $this->autre = $this->medecin([]);
        $this->activer($this->autre->user);
        $pediatrie = Specialite::create(['nom' => 'Pédiatrie', 'slug' => 'pediatrie', 'ordre' => 2]);
        $this->pediatre = $this->medecin([], $pediatrie, ['garde_jusqu_a' => $this->lundi('18:00')]);
        $this->activer($this->pediatre->user);

        $this->type = $this->typeConsultation($this->garde, '10.00', 20);
        $this->patient = $this->patient();
        $this->demande = $this->demande($this->patient);
    }

    private function envoyer(array $donnees = [], ?DemandeConsultation $demande = null, ?User $patient = null): TestResponse
    {
        return $this->actingAs($patient ?? $this->patient)->post(route('rdv.demande.du-jour.envoyer', $demande ?? $this->demande), $donnees + [
            'type_consultation_id' => $this->type->id,
            'mode' => 'video',
            'delai_minutes' => 120,
        ]);
    }

    private function demandeDuJour(): DemandeDuJour
    {
        $this->envoyer()->assertRedirect();

        return DemandeDuJour::sole();
    }

    private function accepter(Medecin $medecin, string $heure, ?DemandeDuJour $demande = null): TestResponse
    {
        return $this->commePersonnel($medecin->user)->post(route('personnel.medecin.du-jour.accepter', $demande ?? DemandeDuJour::sole()), [
            'debut' => '2026-12-07 '.$heure,
        ]);
    }

    /** Médecin de la spécialité, pas encore vérifié à l'Ordre (la fabrique le vérifie d'office). */
    private function nonVerifie(array $attributs = []): Medecin
    {
        $medecin = $this->medecin([], null, $attributs);
        $medecin->forceFill(['ordre_verifie_le' => null])->save();
        $this->activer($medecin->user);

        return $medecin;
    }

    /** @return list<string> */
    private function destinataires(): array
    {
        return array_column($this->sms->envoyes, 'telephone');
    }

    // --- Demande du patient -------------------------------------------------

    public function test_le_patient_demande_une_consultation_du_jour_et_les_medecins_de_garde_sont_prevenus(): void
    {
        $finie = $this->medecin([], null, ['garde_jusqu_a' => $this->lundi('09:00')]);
        $nonVerifie = $this->nonVerifie(['garde_jusqu_a' => $this->lundi('18:00')]);

        $this->envoyer()->assertRedirect(route('rdv.du-jour.voir', DemandeDuJour::sole()));

        $demande = DemandeDuJour::sole();
        $this->assertSame(DemandeDuJour::EN_ATTENTE, $demande->statut);
        $this->assertSame(ModeConsultation::Video, $demande->mode);
        $this->assertSame('2026-12-07 12:00', $demande->au_plus_tard->setTimezone('Africa/Kinshasa')->format('Y-m-d H:i'));
        $this->assertSame($this->type->id, $demande->type_consultation_id);
        $this->assertSame($this->type->specialite_id, $demande->specialite_id);
        $this->assertSame($this->patient->id, $demande->patient_id);
        $this->assertSame(1, $demande->medecins_alertes);
        $this->assertSame('en_attente_medecin', $this->demande->fresh()->statut);

        // Seul le médecin de garde, vérifié, de la spécialité ; jamais le motif ni le patient dans le SMS (NOT-02).
        $this->assertSame([$this->garde->user->telephone], $this->destinataires());
        $this->assertSame('MEDIHOME : nouvelle demande de consultation du jour, a commencer au plus tard a 12:00. Ouvrez votre espace medecin pour l\'accepter.',
            $this->sms->envoyes[0]['message']);
        $this->assertNotContains($finie->user->telephone, $this->destinataires());
        $this->assertNotContains($nonVerifie->user->telephone, $this->destinataires());

        // Double envoi : la demande attend déjà un médecin, le patient retrouve sa page d'attente.
        $this->envoyer()->assertRedirect(route('rdv.du-jour.voir', $demande));
        $this->assertSame(1, DemandeDuJour::count());
        $this->assertCount(1, $this->sms->envoyes);
    }

    public function test_sans_medecin_de_garde_la_demande_ne_part_pas(): void
    {
        $this->garde->forceFill(['garde_jusqu_a' => $this->lundi('09:59')])->save();

        $this->envoyer()->assertSessionHasErrors(['du_jour' => 'Aucun médecin n\'est de garde en ce moment pour cette consultation. Choisissez plutôt un créneau.']);
        $this->actingAs($this->patient)->get(route('rdv.demande.du-jour', [$this->demande, 'type' => $this->type->id]))
            ->assertInertia(fn ($page) => $page->where('medecinsDeGarde', 0));

        $this->assertSame(0, DemandeDuJour::count());
        $this->assertSame('ouverte', $this->demande->fresh()->statut);
        $this->assertSame([], $this->sms->envoyes);
    }

    public function test_la_page_de_demande_montre_le_prix_les_delais_et_les_medecins_de_garde(): void
    {
        $this->actingAs($this->patient)->get(route('rdv.demande.du-jour', [$this->demande, 'type' => $this->type->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('RendezVous/DemandeDuJour')
                ->where('demande.id', $this->demande->id)
                ->where('type.id', $this->type->id)
                ->where('type.prix', '10,00 USD')
                ->where('delais', [
                    ['minutes' => 60, 'libelle' => 'Dans l\'heure', 'heure' => '11:00'],
                    ['minutes' => 120, 'libelle' => 'Dans les 2 heures', 'heure' => '12:00'],
                    ['minutes' => 240, 'libelle' => 'Dans les 4 heures', 'heure' => '14:00'],
                ])
                ->where('medecinsDeGarde', 1)
                ->where('delaiPaiementMinutes', 15));
    }

    public function test_le_patient_choisit_la_video_ou_le_telephone_et_un_delai_propose(): void
    {
        $this->envoyer(['mode' => 'domicile'])->assertSessionHasErrors('mode');
        $this->envoyer(['delai_minutes' => 90])->assertSessionHasErrors('delai_minutes');
        $this->envoyer(['type_consultation_id' => (string) Str::uuid()])->assertSessionHasErrors('type_consultation_id');
        $sansPrix = $this->typeConsultation($this->garde, null);
        $this->envoyer(['type_consultation_id' => $sansPrix->id])->assertSessionHasErrors('du_jour');

        $this->assertSame(0, DemandeDuJour::count());
        $this->assertSame([], $this->sms->envoyes);

        $this->envoyer(['mode' => 'telephone', 'delai_minutes' => 60])->assertRedirect();
        $this->assertSame(ModeConsultation::Telephone, DemandeDuJour::sole()->mode);
    }

    public function test_une_seule_demande_du_jour_a_la_fois_et_trois_par_jour_au_plus(): void
    {
        $premiere = $this->demandeDuJour();
        $this->envoyer([], $this->demande($this->patient))
            ->assertSessionHasErrors(['du_jour' => 'Vous avez déjà une demande du jour en cours. Attendez la réponse d\'un médecin ou annulez-la.']);

        foreach (range(2, 3) as $numero) {
            $this->actingAs($this->patient)->post(route('rdv.du-jour.annuler', DemandeDuJour::where('statut', DemandeDuJour::EN_ATTENTE)->sole()));
            $this->envoyer([], $this->demande($this->patient))->assertRedirect();
        }
        $this->actingAs($this->patient)->post(route('rdv.du-jour.annuler', DemandeDuJour::where('statut', DemandeDuJour::EN_ATTENTE)->sole()));

        $this->envoyer([], $this->demande($this->patient))
            ->assertSessionHasErrors(['du_jour' => 'Vous avez déjà fait 3 demandes du jour aujourd\'hui. Choisissez plutôt un créneau.']);
        $this->assertSame(3, DemandeDuJour::count());
        $this->assertSame(DemandeDuJour::ANNULEE, $premiere->fresh()->statut);
    }

    public function test_la_base_refuse_deux_demandes_du_jour_en_attente_pour_un_patient(): void
    {
        $premiere = $this->demandeDuJour();

        try {
            DB::transaction(fn () => DB::table('demandes_du_jour')->insert([
                'id' => (string) Str::uuid(),
                'demande_id' => $this->demande($this->patient)->id,
                'patient_id' => $this->patient->id,
                'type_consultation_id' => $this->type->id,
                'specialite_id' => $this->type->specialite_id,
                'mode' => 'video',
                'au_plus_tard' => $premiere->au_plus_tard,
                'statut' => 'en_attente',
                'created_at' => now(),
                'updated_at' => now(),
            ]));
            $this->fail('La base aurait dû refuser une seconde demande en attente.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('demandes_du_jour_une_en_attente_par_patient', $e->getMessage());
        }
    }

    public function test_une_demande_close_urgente_ou_d_un_autre_patient_ne_part_pas(): void
    {
        $autrePatient = $this->patient();
        $this->envoyer([], $this->demande($autrePatient))->assertNotFound();

        $reservee = $this->rendezVousExistant($this->autre, $this->patient, $this->lundi('15:00'))->demande;
        $this->envoyer([], $reservee)->assertRedirect();

        $urgence = $this->demande($this->patient, 'orientee_urgence');
        $this->envoyer([], $urgence)->assertRedirect(route('rdv.demande.urgence', $urgence));

        $this->assertSame(0, DemandeDuJour::count());
        $this->assertSame([], $this->sms->envoyes);
    }

    public function test_un_patient_avec_un_creneau_en_attente_de_paiement_doit_d_abord_le_regler(): void
    {
        $this->rendezVousExistant($this->autre, $this->patient, $this->lundi('15:00'), 20, StatutRendezVous::EnAttentePaiement);

        $this->envoyer()->assertSessionHasErrors(['du_jour' => 'Vous avez un créneau en attente de paiement : payez-le ou annulez-le d\'abord.']);
        $this->assertSame(0, DemandeDuJour::count());
    }

    public function test_pendant_la_demande_du_jour_le_patient_ne_reserve_pas_de_creneau(): void
    {
        $demande = $this->demandeDuJour();
        $avecPlages = $this->medecin([[1, '15:00', '16:00']]);

        $this->actingAs($this->patient)->get(route('rdv.demande.choix', $this->demande))->assertRedirect(route('rdv.du-jour.voir', $demande));
        $this->actingAs($this->patient)->get(route('rdv.demande.creneaux', [$this->demande, 'type' => $this->type->id, 'medecin' => 'premier']))
            ->assertRedirect(route('rdv.du-jour.voir', $demande));
        $this->actingAs($this->patient)->post(route('rdv.demande.reserver', $this->demande), [
            'medecin_id' => $avecPlages->id, 'type_consultation_id' => $this->type->id, 'debut' => '2026-12-07 15:00',
        ])->assertSessionHasErrors(['creneau' => 'Cette demande attend un médecin pour aujourd\'hui. Annulez-la pour choisir un créneau.']);

        // Une autre demande non plus : l'acceptation créerait une seconde attente de paiement.
        $this->actingAs($this->patient)->post(route('rdv.demande.reserver', $this->demande($this->patient)), [
            'medecin_id' => $avecPlages->id, 'type_consultation_id' => $this->type->id, 'debut' => '2026-12-07 15:00',
        ])->assertSessionHasErrors(['creneau' => 'Vous avez une demande de consultation du jour en cours : attendez la réponse d\'un médecin, ou annulez-la avant de réserver un créneau.']);

        $this->assertSame(0, RendezVous::count());
    }

    public function test_la_page_d_attente_suit_la_demande(): void
    {
        $demande = $this->demandeDuJour();

        $this->actingAs($this->patient)->get(route('rdv.du-jour.voir', $demande))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('RendezVous/AttenteDuJour')
                ->where('demandeDuJour.statut', 'en_attente')
                ->where('demandeDuJour.au_plus_tard', '12:00')
                ->where('demandeDuJour.mode', 'video')
                ->where('demandeDuJour.medecins_alertes', 1)
                ->where('demandeDuJour.type', $this->type->nom));

        $this->accepter($this->garde, '10:30');
        $rdv = RendezVous::sole();
        $this->actingAs($this->patient)->get(route('rdv.du-jour.voir', $demande))->assertRedirect(route('rdv.voir', $rdv));

        $this->actingAs($this->patient())->get(route('rdv.du-jour.voir', $demande))->assertNotFound();
    }

    // --- Médecin : voir et accepter -----------------------------------------

    public function test_le_medecin_de_la_specialite_voit_la_demande_sans_l_identite_ni_le_motif_du_patient(): void
    {
        $this->patient->forceFill(['nom' => 'KABONGO-INCOGNITO', 'prenom' => 'Aurelie-Incognito'])->save();
        $this->demandeDuJour();

        $reponse = $this->commePersonnel($this->autre->user)->get(route('personnel.medecin.du-jour'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Personnel/Medecin/ConsultationsDuJour')
                ->has('demandes', 1)
                ->where('demandes.0.type', $this->type->nom)
                ->where('demandes.0.mode', 'video')
                ->where('demandes.0.au_plus_tard', '12:00')
                ->where('demandes.0.heures.0.valeur', '2026-12-07 10:20')
                ->where('demandes.0.heures.0.libelle', '10:20 (dans 20 min)')
                ->where('demandes.0.heures.20.valeur', '2026-12-07 12:00')
                ->has('demandes.0.heures', 21)
                ->where('garde.active', false));

        foreach (['Toux', 'KABONGO-INCOGNITO', 'Aurelie-Incognito', (string) $this->patient->telephone, $this->demande->id] as $secret) {
            $this->assertStringNotContainsString($secret, $reponse->getContent());
        }

        $this->commePersonnel($this->pediatre->user)->get(route('personnel.medecin.du-jour'))
            ->assertInertia(fn ($page) => $page->has('demandes', 0)->where('garde.active', true)->where('garde.jusqu_a', '18:00'));
    }

    public function test_le_premier_medecin_qui_accepte_fixe_l_heure_et_le_patient_est_prevenu(): void
    {
        $demande = $this->demandeDuJour();
        $this->sms->envoyes = [];

        $this->accepter($this->autre, '10:30')
            ->assertRedirect(route('personnel.medecin.du-jour'))
            ->assertSessionHas('succes');

        $rdv = RendezVous::sole();
        $this->assertSame(StatutRendezVous::EnAttentePaiement, $rdv->statut);
        $this->assertSame($this->autre->id, $rdv->medecin_id);
        $this->assertSame($this->patient->id, $rdv->patient_id);
        $this->assertSame($this->demande->id, $rdv->demande_id);
        $this->assertSame($demande->id, $rdv->demande_du_jour_id);
        $this->assertSame('10:30', $rdv->debut->setTimezone('Africa/Kinshasa')->format('H:i'));
        $this->assertSame('10:50', $rdv->fin->setTimezone('Africa/Kinshasa')->format('H:i'));
        $this->assertSame('10:15', $rdv->expire_le->setTimezone('Africa/Kinshasa')->format('H:i'));
        $this->assertSame(ModeConsultation::Video, $rdv->mode);
        $this->assertSame('10.00', (string) $rdv->prix);
        $this->assertSame('USD', $rdv->devise);

        $demande->refresh();
        $this->assertSame(DemandeDuJour::ACCEPTEE, $demande->statut);
        $this->assertSame($this->autre->id, $demande->medecin_id);
        $this->assertSame($rdv->id, $demande->rendez_vous_id);
        $this->assertNotNull($demande->accepte_le);
        $this->assertSame('reservee', $this->demande->fresh()->statut);

        $this->assertSame([[
            'telephone' => $this->patient->telephone,
            'message' => 'MEDIHOME : un medecin peut vous recevoir aujourd\'hui a 10:30. Payez avant 10:15 dans l\'application pour confirmer.',
        ]], $this->sms->envoyes);
    }

    public function test_une_demande_acceptee_ne_l_est_pas_une_seconde_fois(): void
    {
        $this->demandeDuJour();
        $this->accepter($this->garde, '10:30')->assertSessionHasNoErrors();

        // Autre médecin, puis le même (double envoi) : refus lisible, un seul rendez-vous.
        $this->accepter($this->autre, '10:40')
            ->assertSessionHasErrors(['acceptation' => 'Un autre médecin a déjà accepté cette demande.']);
        $this->accepter($this->garde, '10:30')
            ->assertSessionHasErrors(['acceptation' => 'Vous avez déjà accepté cette demande : consultation à 10:30.']);

        $this->assertSame(1, RendezVous::count());
        $this->assertSame($this->garde->id, DemandeDuJour::sole()->medecin_id);
    }

    public function test_l_heure_choisie_est_l_une_des_heures_proposees(): void
    {
        $this->demandeDuJour();

        // Trop tôt pour payer, après la limite du patient, hors du pas de 5 minutes.
        foreach (['10:10', '12:05', '10:32'] as $heure) {
            $this->accepter($this->garde, $heure)
                ->assertSessionHasErrors(['acceptation' => 'Choisissez une des heures proposées.']);
        }
        $this->commePersonnel($this->garde->user)->post(route('personnel.medecin.du-jour.accepter', DemandeDuJour::sole()), ['debut' => 'demain'])
            ->assertSessionHasErrors('debut');

        $this->assertSame(0, RendezVous::count());
        $this->assertSame(DemandeDuJour::EN_ATTENTE, DemandeDuJour::sole()->statut);
    }

    public function test_le_medecin_ne_peut_pas_accepter_sur_un_de_ses_rendez_vous_ou_une_absence(): void
    {
        $this->rendezVousExistant($this->garde, $this->patient(), $this->lundi('10:30'), 20);
        $absence = new AbsenceMedecin(['debut' => $this->lundi('11:10'), 'fin' => $this->lundi('12:00')]);
        $absence->medecin_id = $this->garde->id;
        $absence->save();
        $this->demandeDuJour();

        $heures = $this->commePersonnel($this->garde->user)->get(route('personnel.medecin.du-jour'))
            ->viewData('page')['props']['demandes'][0]['heures'];
        $this->assertSame(['10:50', '12:00'], array_map(fn ($h) => substr($h['valeur'], 11), $heures));

        foreach (['10:20', '10:30', '11:00', '11:30'] as $heure) {
            $this->accepter($this->garde, $heure)->assertSessionHasErrors(['acceptation' => 'Choisissez une des heures proposées.']);
        }
        $this->accepter($this->garde, '10:50')->assertSessionHasNoErrors();
        $this->assertSame('10:50', RendezVous::where('demande_du_jour_id', DemandeDuJour::sole()->id)->sole()->debut->setTimezone('Africa/Kinshasa')->format('H:i'));
    }

    public function test_hors_de_sa_specialite_ou_non_verifie_le_medecin_n_accepte_pas(): void
    {
        $demande = $this->demandeDuJour();
        $this->accepter($this->pediatre, '10:30', $demande)->assertNotFound();

        $nonVerifie = $this->nonVerifie();
        $this->accepter($nonVerifie, '10:30', $demande)
            ->assertSessionHasErrors(['acceptation' => 'Vous n\'êtes pas encore proposé aux patients : vous ne pouvez pas accepter de consultation.']);

        $this->assertSame(0, RendezVous::count());
    }

    // --- Expiration et annulation ---------------------------------------------

    public function test_a_l_heure_limite_la_demande_expire_et_le_patient_est_prevenu_une_seule_fois(): void
    {
        $this->envoyer(['delai_minutes' => 60])->assertRedirect();
        $demande = DemandeDuJour::sole();
        $this->sms->envoyes = [];

        // 10:39 : un début à 11:00 est encore possible (20 minutes pour payer).
        $this->travelTo($this->lundi('10:39'));
        $this->artisan('rdv:expirer-demandes-du-jour')->assertSuccessful();
        $this->assertSame(DemandeDuJour::EN_ATTENTE, $demande->fresh()->statut);

        $this->travelTo($this->lundi('10:41'));
        $this->artisan('rdv:expirer-demandes-du-jour')->assertSuccessful();
        $this->artisan('rdv:expirer-demandes-du-jour')->assertSuccessful();

        $this->assertSame(DemandeDuJour::EXPIREE, $demande->fresh()->statut);
        $this->assertSame('ouverte', $this->demande->fresh()->statut);
        $this->assertSame([[
            'telephone' => $this->patient->telephone,
            'message' => 'MEDIHOME : aucun medecin n\'a pu accepter votre demande a temps. Vous n\'avez rien paye : vous pouvez choisir un creneau dans l\'application.',
        ]], $this->sms->envoyes);

        $this->accepter($this->garde, '11:00')->assertSessionHasErrors(['acceptation' => 'Cette demande a expiré : le patient n\'a pas trouvé de médecin à temps.']);
        $this->commePersonnel($this->garde->user)->get(route('personnel.medecin.du-jour'))->assertInertia(fn ($page) => $page->has('demandes', 0));
        $this->assertSame(0, RendezVous::count());
    }

    public function test_le_patient_annule_sa_demande_tant_qu_aucun_medecin_n_a_accepte(): void
    {
        $demande = $this->demandeDuJour();
        $this->actingAs($this->patient())->post(route('rdv.du-jour.annuler', $demande))->assertNotFound();

        $this->actingAs($this->patient)->post(route('rdv.du-jour.annuler', $demande))
            ->assertRedirect(route('rdv.demande.choix', $this->demande));
        $this->assertSame(DemandeDuJour::ANNULEE, $demande->fresh()->statut);
        $this->assertSame('ouverte', $this->demande->fresh()->statut);

        // Double envoi : sans effet, la demande reste annulée.
        $this->actingAs($this->patient)->post(route('rdv.du-jour.annuler', $demande))
            ->assertRedirect(route('rdv.demande.choix', $this->demande))->assertSessionHasNoErrors();
        $this->assertSame(DemandeDuJour::ANNULEE, $demande->fresh()->statut);

        $this->accepter($this->garde, '10:30')->assertSessionHasErrors(['acceptation' => 'Le patient a annulé cette demande.']);
        $this->assertSame(0, RendezVous::count());
    }

    public function test_apres_l_acceptation_le_patient_annule_le_rendez_vous_et_non_la_demande(): void
    {
        $demande = $this->demandeDuJour();
        $this->accepter($this->garde, '10:30');

        $this->actingAs($this->patient)->post(route('rdv.du-jour.annuler', $demande))
            ->assertSessionHasErrors(['du_jour' => 'Un médecin a déjà accepté : annulez le rendez-vous depuis « Mes rendez-vous ».']);
        $this->assertSame(DemandeDuJour::ACCEPTEE, $demande->fresh()->statut);
    }

    // --- Paiement -------------------------------------------------------------

    public function test_payee_la_consultation_du_jour_est_confirmee_et_le_medecin_prevenu(): void
    {
        $this->demandeDuJour();
        $this->accepter($this->garde, '10:30');
        $rdv = RendezVous::sole();
        $paiement = $this->paiementExistant($rdv, StatutPaiement::EnAttente);
        $this->sms->envoyes = [];

        $this->envoyerRappel($this->simulation()->rappelSigne('paiement', $paiement->cle_idempotence,
            (string) $paiement->reference_fournisseur, true, '10.00', 'USD'))->assertOk();

        $this->assertSame(StatutRendezVous::Confirme, $rdv->fresh()->statut);
        $this->assertContains([
            'telephone' => $this->garde->user->telephone,
            'message' => 'MEDIHOME : la consultation du jour de 10:30 est payee, elle est confirmee.',
        ], $this->sms->envoyes);
    }

    public function test_payee_en_retard_la_consultation_du_jour_est_reprise_si_l_heure_est_encore_libre(): void
    {
        $this->demandeDuJour();
        $this->accepter($this->garde, '10:30');
        $rdv = RendezVous::sole();

        $this->travelTo($this->lundi('10:16'));
        app(ReservationService::class)->expirerAttentesEchues();
        $this->assertSame(StatutRendezVous::Expire, $rdv->fresh()->statut);

        $this->assertSame(ReservationService::REPRIS, app(ReservationService::class)->confirmerApresPaiement($rdv));
        $this->assertSame(StatutRendezVous::Confirme, $rdv->fresh()->statut);
    }

    // --- Garde du médecin -----------------------------------------------------

    public function test_le_medecin_prend_et_arrete_sa_garde(): void
    {
        $this->commePersonnel($this->autre->user)->post(route('personnel.medecin.garde'), ['heures' => 2])
            ->assertRedirect()->assertSessionHas('succes');
        $this->assertSame('12:00', $this->autre->fresh()->garde_jusqu_a->setTimezone('Africa/Kinshasa')->format('H:i'));

        $this->commePersonnel($this->autre->user)->post(route('personnel.medecin.garde'), ['heures' => 3])->assertSessionHasErrors('heures');

        $this->commePersonnel($this->autre->user)->delete(route('personnel.medecin.garde.arreter'))->assertRedirect();
        $this->assertNull($this->autre->fresh()->garde_jusqu_a);

        $nonVerifie = $this->nonVerifie();
        $this->commePersonnel($nonVerifie->user)->post(route('personnel.medecin.garde'), ['heures' => 2])
            ->assertSessionHasErrors(['garde' => 'Vous n\'êtes pas encore proposé aux patients : la garde n\'est pas possible.']);
        $this->assertNull($nonVerifie->fresh()->garde_jusqu_a);
    }

    // --- Accès ------------------------------------------------------------------

    public function test_les_autres_roles_n_entrent_pas(): void
    {
        $demande = $this->demandeDuJour();
        $caisse = $this->personnelActive('caisse');

        $this->commePersonnel($caisse)->get(route('personnel.medecin.du-jour'))->assertForbidden();
        $this->commePersonnel($caisse)->post(route('personnel.medecin.du-jour.accepter', $demande), ['debut' => '2026-12-07 10:30'])->assertForbidden();
        $this->commePersonnel($caisse)->post(route('personnel.medecin.garde'), ['heures' => 2])->assertForbidden();
        $this->actingAs($this->patient)->get(route('personnel.medecin.du-jour'))->assertForbidden();
        $this->commePersonnel($this->garde->user)->get(route('rdv.du-jour.voir', $demande))->assertForbidden();

        $this->assertSame(0, RendezVous::count());
    }

    public function test_l_accueil_du_medecin_signale_les_demandes_du_jour_et_sa_garde(): void
    {
        $this->demandeDuJour();

        $this->commePersonnel($this->garde->user)->get(route('personnel.medecin.accueil'))
            ->assertInertia(fn ($page) => $page
                ->where('resume.demandesDuJour', 1)
                ->where('resume.gardeJusqua', '18:00'));
        $this->commePersonnel($this->pediatre->user)->get(route('personnel.medecin.accueil'))
            ->assertInertia(fn ($page) => $page->where('resume.demandesDuJour', 0));
        $this->commePersonnel($this->autre->user)->get(route('personnel.medecin.accueil'))
            ->assertInertia(fn ($page) => $page->where('resume.demandesDuJour', 1)->where('resume.gardeJusqua', null));
    }

    public function test_mes_rendez_vous_montre_la_demande_du_jour_en_cours(): void
    {
        $demande = $this->demandeDuJour();

        $this->actingAs($this->patient)->get(route('rdv.index'))
            ->assertInertia(fn ($page) => $page
                ->has('demandesDuJour', 1)
                ->where('demandesDuJour.0.id', $demande->id)
                ->where('demandesDuJour.0.au_plus_tard', '12:00')
                ->has('demandesOuvertes', 0));
    }
}
