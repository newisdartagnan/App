<?php

namespace Tests\Feature\Teleconsultation;

use App\Enums\ModeConsultation;
use App\Enums\StatutConsultation;
use App\Enums\StatutRendezVous;
use App\Models\Consultation;
use App\Models\RendezVous;
use App\Services\RendezVous\RappelsService;
use App\Services\Teleconsultation\FinConsultation;
use App\Sms\EnvoyeurSms;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Support\EnvoyeurSmsFactice;
use Tests\Support\ParcoursConsultation;
use Tests\Support\ParcoursRendezVous;
use Tests\Support\PersonnelDeTest;
use Tests\TestCase;

/**
 * Mode « téléphone » : le patient choisit d'être appelé par le médecin sur
 * son numéro vérifié, au lieu de l'appel vidéo. Aucun navigateur ne prouve
 * la présence : le médecin déclare « le patient a répondu », puis termine
 * après la durée minimale ; le patient injoignable ou le médecin qui
 * n'appelle pas suivent les règles d'absence (RG-06), interruption RG-07.
 */
class ConsultationTelephoneTest extends TestCase
{
    use ParcoursConsultation, ParcoursRendezVous, PersonnelDeTest, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        // Lundi 7 décembre 2026, 08:55 : la salle est ouverte (rendez-vous à 09:00).
        $this->preparerConsultation('08:55');
        $this->rdv->forceFill(['mode' => ModeConsultation::Telephone])->save();
    }

    private function medecinOuvreLaPage(): void
    {
        $this->commeMedecinRdv()->get($this->adresse('personnel.medecin.consultation'))->assertOk();
    }

    private function appelRepondu()
    {
        return $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.appel-repondu'));
    }

    // --- Réservation -----------------------------------------------------------------------------------

    public function test_le_patient_choisit_le_telephone_a_la_reservation_et_la_video_reste_le_defaut(): void
    {
        $medecin = $this->medecin([[1, '11:00', '12:00']]);
        $type = $this->typeConsultation($medecin, '15.00', 20);
        $patient = $this->patient();
        $reserver = fn (array $autres) => $this->actingAs($patient)->post(route('rdv.demande.reserver', $demande = $this->demande($patient)), $autres + [
            'medecin_id' => $medecin->id, 'type_consultation_id' => $type->id, 'debut' => $this->lundi('11:00')->toIso8601String(),
        ]);

        $reserver(['mode' => 'telephone'])->assertRedirect();
        $this->assertSame(ModeConsultation::Telephone, RendezVous::where('patient_id', $patient->id)->sole()->mode);
        RendezVous::where('patient_id', $patient->id)->update(['statut' => StatutRendezVous::Expire->value]);

        $reserver([])->assertRedirect();
        $this->assertSame(ModeConsultation::Video, RendezVous::where('patient_id', $patient->id)->where('statut', StatutRendezVous::EnAttentePaiement->value)->sole()->mode);

        $reserver(['mode' => 'pigeon'])->assertSessionHasErrors('mode');
    }

    public function test_le_patient_voit_qu_il_sera_appele_et_n_entre_pas_dans_la_salle_video(): void
    {
        $this->commePatientRdv()->get(route('rdv.voir', $this->rdv))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('rendezVous.mode', 'telephone')
                ->where('rendezVous.mode_libelle', 'Par téléphone')
                ->where('telephone', $this->patientRdv->telephone)
                ->where('actions.rejoindre', false)
                ->where('actions.suivre_appel', true));

        $this->commePatientRdv()->get($this->adresse('consultation'))
            ->assertRedirect(route('rdv.voir', $this->rdv))
            ->assertSessionHasErrors(['consultation' => 'Consultation par téléphone : le médecin vous appelle sur votre numéro, vous n\'avez rien à ouvrir.']);

        // Les battements de présence de l'appel vidéo ne comptent pas.
        $this->medecinOuvreLaPage();
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.presence'))->assertForbidden();
        $this->assertSame(StatutConsultation::EnAttente, Consultation::sole()->statut);
    }

    public function test_seul_le_medecin_du_rendez_vous_voit_le_numero_et_seulement_au_telephone(): void
    {
        $this->commeMedecinRdv()->get($this->adresse('personnel.medecin.consultation'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Personnel/Medecin/Consultation')
                ->where('rendezVous.mode', 'telephone')
                ->where('rendezVous.telephone', $this->patientRdv->telephone));

        $this->commePersonnel($this->medecinActive()->user)->get($this->adresse('personnel.medecin.consultation'))->assertNotFound();

        $this->rdv->forceFill(['mode' => ModeConsultation::Video])->save();
        $this->commeMedecinRdv()->get($this->adresse('personnel.medecin.consultation'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('rendezVous.mode', 'video')->where('rendezVous.telephone', null));
    }

    // --- Appel répondu, fin ----------------------------------------------------------------------------

    public function test_le_medecin_declare_l_appel_repondu_puis_termine_apres_la_duree_minimale(): void
    {
        $this->medecinOuvreLaPage();
        $this->travelTo($this->lundi('09:01'));
        $this->appelRepondu()->assertOk()->assertJsonPath('statut', 'en_cours')->assertJsonPath('actions', ['interrompre']);

        $c = Consultation::sole();
        $this->assertSame(StatutConsultation::EnCours, $c->statut);
        $this->assertTrue($c->debut_le->equalTo($this->lundi('09:01')));

        // Double clic : refusé, rien ne change.
        $this->appelRepondu()->assertForbidden();

        $this->travel(60)->seconds();
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.terminer'))->assertForbidden();

        $this->travel(61)->seconds();
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.terminer'))->assertOk()->assertJsonPath('statut', 'terminee');
        $this->assertSame(StatutRendezVous::Termine, $this->rdv->fresh()->statut);
        $this->assertSame(121, Consultation::sole()->secondes_ensemble);
    }

    public function test_l_appel_repondu_est_reserve_au_medecin_du_rendez_vous_au_telephone_et_dans_la_fenetre(): void
    {
        $this->medecinOuvreLaPage();
        $this->commePatientRdv()->postJson($this->adresse('personnel.medecin.consultation.appel-repondu'))->assertForbidden();
        $this->commePersonnel($this->medecinActive()->user)->postJson($this->adresse('personnel.medecin.consultation.appel-repondu'))->assertForbidden();
        $this->commePersonnel($this->personnelActive('caisse'))->postJson($this->adresse('personnel.medecin.consultation.appel-repondu'))->assertForbidden();

        // En vidéo, seule la présence réelle des navigateurs démarre la consultation.
        $this->rdv->forceFill(['mode' => ModeConsultation::Video])->save();
        $this->appelRepondu()->assertForbidden();
        $this->rdv->forceFill(['mode' => ModeConsultation::Telephone])->save();

        // Salle fermée.
        $this->travelTo($this->lundi('10:21'));
        $this->appelRepondu()->assertForbidden();

        $this->assertSame(StatutConsultation::EnAttente, Consultation::sole()->statut);
    }

    public function test_le_medecin_n_annonce_pas_l_appel_avant_d_avoir_ouvert_la_consultation(): void
    {
        $this->appelRepondu()->assertForbidden();
        $this->assertSame(0, Consultation::count());
    }

    public function test_un_appel_coupe_trop_tot_est_interrompu_et_le_patient_rembourse(): void
    {
        $this->medecinOuvreLaPage();
        $this->appelRepondu()->assertOk();
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.interrompre'))->assertOk()->assertJsonPath('statut', 'interrompue');

        $this->assertSame(StatutRendezVous::AnnuleParMedecin, $this->rdv->fresh()->statut);
    }

    // --- Absences ----------------------------------------------------------------------------------------

    public function test_patient_injoignable_constate_dix_minutes_apres_l_heure_par_le_medecin_venu_a_l_heure(): void
    {
        $this->medecinOuvreLaPage();
        $this->travelTo($this->lundi('09:09'));
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.patient-absent'))->assertForbidden();

        $this->travelTo($this->lundi('09:10'));
        $this->commeMedecinRdv()->getJson($this->adresse('personnel.medecin.consultation.fin'))->assertOk()
            ->assertJsonPath('actions', ['appel_repondu', 'patient_absent']);
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.patient-absent'))->assertOk()->assertJsonPath('statut', 'patient_absent');

        $this->assertSame(StatutRendezVous::AbsencePatient, $this->rdv->fresh()->statut);
    }

    public function test_pas_d_injoignable_quand_l_appel_a_eu_lieu_ni_pour_un_medecin_en_retard(): void
    {
        $this->medecinOuvreLaPage();
        $this->appelRepondu()->assertOk();
        $this->travelTo($this->lundi('09:15'));
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.patient-absent'))->assertForbidden();

        // Autre rendez-vous : le médecin ouvre la consultation 15 minutes après l'heure.
        $this->preparerConsultation('09:15');
        $this->rdv->forceFill(['mode' => ModeConsultation::Telephone])->save();
        $this->medecinOuvreLaPage();
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.patient-absent'))->assertForbidden();
    }

    public function test_le_patient_signale_que_le_medecin_n_a_pas_appele_sans_avoir_rien_ouvert(): void
    {
        $this->travelTo($this->lundi('09:09'));
        $this->commePatientRdv()->getJson($this->adresse('consultation.fin'))->assertOk()->assertJsonPath('actions', []);
        $this->commePatientRdv()->postJson($this->adresse('consultation.medecin-absent'))->assertForbidden();

        $this->travelTo($this->lundi('09:10'));
        $this->commePatientRdv()->getJson($this->adresse('consultation.fin'))->assertOk()->assertJsonPath('actions', ['medecin_absent']);
        $this->commePatientRdv()->postJson($this->adresse('consultation.medecin-absent'))->assertOk()->assertJsonPath('statut', 'medecin_absent');

        $this->assertSame(StatutRendezVous::AbsenceMedecin, $this->rdv->fresh()->statut);
    }

    public function test_le_patient_ne_peut_plus_signaler_l_absence_une_fois_l_appel_repondu(): void
    {
        $this->medecinOuvreLaPage();
        $this->appelRepondu()->assertOk();
        $this->travelTo($this->lundi('09:20'));

        $this->commePatientRdv()->postJson($this->adresse('consultation.medecin-absent'))->assertForbidden();
        $this->assertSame(StatutConsultation::EnCours, Consultation::sole()->statut);
    }

    // --- Fermeture de la salle (tâche planifiée) ----------------------------------------------------------

    public function test_a_la_fermeture_un_appel_jamais_annonce_est_une_absence_du_medecin(): void
    {
        $this->medecinOuvreLaPage();
        $this->travelTo($this->lundi('10:21'));

        $this->assertSame(1, app(FinConsultation::class)->constaterLesSallesFermees()['medecin_absent']);
        $this->assertSame(StatutRendezVous::AbsenceMedecin, $this->rdv->fresh()->statut);
    }

    public function test_a_la_fermeture_un_appel_assez_long_est_termine(): void
    {
        $this->medecinOuvreLaPage();
        $this->travelTo($this->lundi('09:00'));
        $this->appelRepondu()->assertOk();
        $this->travelTo($this->lundi('10:21'));

        $this->assertSame(1, app(FinConsultation::class)->constaterLesSallesFermees()['terminees']);
        $this->assertSame(StatutRendezVous::Termine, $this->rdv->fresh()->statut);
    }

    // --- Rappels SMS ------------------------------------------------------------------------------------

    public function test_le_rappel_dit_que_le_medecin_appellera(): void
    {
        $sms = new EnvoyeurSmsFactice;
        $this->app->instance(EnvoyeurSms::class, $sms);
        $this->travelTo($this->lundi('08:05'));

        app(RappelsService::class)->envoyer();

        $this->assertSame('MEDIHOME : rappel, votre consultation commence a 09:00. Le medecin vous appellera sur ce numero.', $sms->envoyes[0]['message'] ?? null);
    }

    public function test_l_aide_sur_l_absence_parle_d_appel_au_patient_et_au_medecin(): void
    {
        $this->medecinOuvreLaPage();
        $this->travelTo($this->lundi('09:02'));

        $this->commePatientRdv()->getJson($this->adresse('consultation.fin'))->assertOk()
            ->assertJsonPath('absenceDisponibleA', '09:10')
            ->assertJsonPath('absenceAide', 'Si le médecin ne vous a pas appelé à 09:10, vous pourrez le signaler ici : vous serez remboursé.');
        $this->commeMedecinRdv()->getJson($this->adresse('personnel.medecin.consultation.fin'))->assertOk()
            ->assertJsonPath('absenceAide', 'Si le patient ne répond pas, vous pourrez le noter injoignable à partir de 09:10.');

        // Une fois le délai passé, le bouton remplace l'aide.
        $this->travelTo($this->lundi('09:10'));
        $this->commePatientRdv()->getJson($this->adresse('consultation.fin'))->assertOk()->assertJsonPath('absenceAide', null);
    }

    public function test_en_video_l_aide_reste_celle_de_la_salle(): void
    {
        $this->rdv->forceFill(['mode' => ModeConsultation::Video])->save();
        $this->commePatientRdv()->get($this->adresse('consultation'))->assertOk();

        $this->commePatientRdv()->getJson($this->adresse('consultation.fin'))->assertOk()->assertJsonPath('absenceAide', null);
    }
}
