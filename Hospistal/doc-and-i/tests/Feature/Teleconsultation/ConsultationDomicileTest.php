<?php

namespace Tests\Feature\Teleconsultation;

use App\Enums\ModeConsultation;
use App\Enums\StatutConsultation;
use App\Enums\StatutRendezVous;
use App\Models\Consultation;
use App\Services\Teleconsultation\AccesRefuse;
use App\Services\Teleconsultation\FinConsultation;
use App\Services\Teleconsultation\Presence;
use App\Sms\EnvoyeurSms;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Support\EnvoyeurSmsFactice;
use Tests\Support\ParcoursConsultation;
use Tests\Support\ParcoursDomicile;
use Tests\Support\ParcoursRendezVous;
use Tests\Support\PersonnelDeTest;
use Tests\TestCase;

/**
 * Mode « à domicile », la visite : pas d'appel vidéo, le médecin ouvre la
 * consultation et note son arrivée chez le patient (début de la
 * consultation), puis termine après la durée minimale. Les embouteillages
 * de Kinshasa donnent un délai plus long qu'en ligne (30 minutes par
 * défaut) : passé ce délai, le patient signale le médecin qui n'est pas
 * venu (remboursé), ou le médecin arrivé à l'heure constate l'absence du
 * patient (qui est prévenu et peut contester). RG-06, RG-07.
 */
class ConsultationDomicileTest extends TestCase
{
    use ParcoursConsultation, ParcoursDomicile, ParcoursRendezVous, PersonnelDeTest, RefreshDatabase;

    private EnvoyeurSmsFactice $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        config(['doc-and-i.domicile.retard_absence_minutes' => 30]);
        $this->sms = new EnvoyeurSmsFactice;
        $this->app->instance(EnvoyeurSms::class, $this->sms);
        // Lundi 7 décembre 2026, 08:55 : visite prévue à 09:00, chez le patient, à la Gombe.
        $this->preparerConsultation('08:55');
        $this->rdv = $this->enVisiteADomicile($this->rdv);
    }

    private function medecinOuvreLaPage(): void
    {
        $this->commeMedecinRdv()->get($this->adresse('personnel.medecin.consultation'))->assertOk();
    }

    private function arrivee(): TestResponse
    {
        return $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.arrivee'));
    }

    /** @return list<string> */
    private function messages(): array
    {
        return array_column($this->sms->envoyes, 'message');
    }

    // --- Ce que voient le patient et le médecin -------------------------------------------------------

    public function test_le_patient_n_ouvre_rien_et_sait_que_le_medecin_vient_chez_lui(): void
    {
        $this->commePatientRdv()->get(route('rdv.voir', $this->rdv))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('rendezVous.mode', 'domicile')
                ->where('rendezVous.mode_libelle', 'À domicile')
                ->where('domicile.adresse', self::ADRESSE)
                ->where('actions.rejoindre', false)
                ->where('actions.suivre_appel', false)
                ->where('actions.suivre_visite', true));

        $this->commePatientRdv()->get($this->adresse('consultation'))
            ->assertRedirect(route('rdv.voir', $this->rdv))
            ->assertSessionHasErrors(['consultation' => 'Consultation à domicile : le médecin vient chez vous, vous n\'avez rien à ouvrir.']);

        // Pas d'appel vidéo : les battements de présence ne comptent pas.
        $this->medecinOuvreLaPage();
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.presence'))->assertForbidden();
        $this->assertSame(StatutConsultation::EnAttente, Consultation::sole()->statut);
    }

    public function test_le_medecin_du_rendez_vous_voit_l_adresse_et_le_numero_du_patient(): void
    {
        $this->commeMedecinRdv()->get($this->adresse('personnel.medecin.consultation'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Personnel/Medecin/Consultation')
                ->where('rendezVous.mode', 'domicile')
                ->where('rendezVous.telephone', $this->patientRdv->telephone)
                ->where('rendezVous.domicile', ['commune' => 'Gombe', 'adresse' => self::ADRESSE, 'repere' => self::REPERE]));

        $this->commePersonnel($this->medecinActive()->user)->get($this->adresse('personnel.medecin.consultation'))->assertNotFound();
    }

    public function test_la_presence_video_est_refusee_a_domicile(): void
    {
        $consultation = $this->entrer($this->medecinRdv->user);

        $this->expectException(AccesRefuse::class);
        app(Presence::class)->battement($consultation, $this->medecinRdv->user);
    }

    // --- Arrivée, fin ----------------------------------------------------------------------------------

    public function test_le_medecin_note_son_arrivee_puis_termine_apres_la_duree_minimale(): void
    {
        $this->medecinOuvreLaPage();
        $this->commeMedecinRdv()->getJson($this->adresse('personnel.medecin.consultation.fin'))->assertOk()
            ->assertJsonPath('libelle', 'En attente du médecin')->assertJsonPath('actions', ['arrivee']);

        $this->travelTo($this->lundi('09:12'));
        $this->arrivee()->assertOk()
            ->assertJsonPath('statut', 'en_cours')->assertJsonPath('libelle', 'Visite en cours')
            ->assertJsonPath('actions', ['interrompre'])->assertJsonPath('message', 'Arrivée notée : la consultation a commencé.');
        $c = Consultation::sole();
        $this->assertTrue($c->debut_le->equalTo($this->lundi('09:12')));

        // Double envoi : refusé, rien ne change.
        $this->arrivee()->assertForbidden();

        $this->travel(119)->seconds();
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.terminer'))->assertForbidden();
        $this->travel(1)->seconds();
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.terminer'))->assertOk()->assertJsonPath('statut', 'terminee');

        $this->assertSame(StatutRendezVous::Termine, $this->rdv->fresh()->statut);
        $this->assertSame(120, Consultation::sole()->secondes_ensemble);
        $this->assertSame(['MEDIHOME : consultation terminee. Le medecin est-il bien venu ? Repondez dans l\'application.'], $this->messages());
    }

    public function test_l_arrivee_est_reservee_au_medecin_du_rendez_vous_a_domicile_et_dans_la_fenetre(): void
    {
        $this->medecinOuvreLaPage();
        $this->commePatientRdv()->postJson($this->adresse('personnel.medecin.consultation.arrivee'))->assertForbidden();
        $this->commePersonnel($this->medecinActive()->user)->postJson($this->adresse('personnel.medecin.consultation.arrivee'))->assertForbidden();
        $this->commePersonnel($this->personnelActive('caisse'))->postJson($this->adresse('personnel.medecin.consultation.arrivee'))->assertForbidden();

        // Au téléphone ou en vidéo, pas d'arrivée à noter ; à domicile, pas d'« appel répondu ».
        $this->rdv->forceFill(['mode' => ModeConsultation::Telephone, 'domicile_commune' => null, 'domicile_adresse' => null, 'domicile_repere' => null, 'frais_deplacement' => null])->save();
        $this->arrivee()->assertForbidden()->assertJsonPath('message', 'Cette action ne concerne que les visites à domicile.');
        $this->rdv = $this->enVisiteADomicile($this->rdv->fresh());
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.appel-repondu'))->assertForbidden();

        // Salle fermée.
        $this->travelTo($this->lundi('10:21'));
        $this->arrivee()->assertForbidden();

        $this->assertSame(StatutConsultation::EnAttente, Consultation::sole()->statut);
    }

    public function test_le_medecin_ouvre_la_consultation_avant_de_noter_son_arrivee(): void
    {
        $this->arrivee()->assertForbidden()->assertJsonPath('message', 'Ouvrez d\'abord la consultation, puis notez votre arrivée.');
        $this->assertSame(0, Consultation::count());
    }

    public function test_une_visite_interrompue_rembourse_le_patient_qui_reprend_un_creneau(): void
    {
        $this->medecinOuvreLaPage();
        $this->arrivee()->assertOk();
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.interrompre'))->assertOk()->assertJsonPath('statut', 'interrompue');

        $this->assertSame([StatutRendezVous::AnnuleParMedecin, 100], [$this->rdv->fresh()->statut, $this->rdv->fresh()->taux_remboursement]);
    }

    // --- Absences ----------------------------------------------------------------------------------------

    public function test_le_medecin_arrive_a_l_heure_constate_l_absence_du_patient_trente_minutes_apres(): void
    {
        $this->medecinOuvreLaPage();
        $this->travelTo($this->lundi('09:29'));
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.patient-absent'))->assertForbidden()
            ->assertJsonPath('message', 'L\'absence se constate 30 minutes après l\'heure du rendez-vous, à partir de 09:30.');

        $this->travelTo($this->lundi('09:30'));
        $this->commeMedecinRdv()->getJson($this->adresse('personnel.medecin.consultation.fin'))->assertOk()->assertJsonPath('actions', ['arrivee', 'patient_absent']);
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.patient-absent'))->assertOk()->assertJsonPath('statut', 'patient_absent');

        $this->assertSame(StatutRendezVous::AbsencePatient, $this->rdv->fresh()->statut);
        // Le patient est prévenu et peut contester (ConfirmationVisiteTest) ; rien de médical dans le SMS.
        $this->assertSame(['MEDIHOME : le medecin a note votre absence au rendez-vous du 07/12 a 09:00. Si c\'est une erreur, repondez dans l\'application.'], $this->messages());
    }

    public function test_pas_d_absence_du_patient_une_fois_le_medecin_arrive_ni_pour_un_medecin_en_retard(): void
    {
        $this->medecinOuvreLaPage();
        $this->arrivee()->assertOk();
        $this->travelTo($this->lundi('09:35'));
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.patient-absent'))->assertForbidden();

        // Autre visite : le médecin ouvre la consultation 35 minutes après l'heure.
        $this->preparerConsultation('09:35');
        $this->rdv = $this->enVisiteADomicile($this->rdv);
        $this->medecinOuvreLaPage();
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.patient-absent'))->assertForbidden();
        $this->assertSame(StatutRendezVous::Confirme, $this->rdv->fresh()->statut);
    }

    public function test_le_patient_signale_le_medecin_qui_n_est_pas_venu_trente_minutes_apres_l_heure(): void
    {
        $this->travelTo($this->lundi('09:12'));
        $this->commePatientRdv()->getJson($this->adresse('consultation.fin'))->assertOk()
            ->assertJsonPath('actions', [])
            ->assertJsonPath('absenceDisponibleA', '09:30')
            ->assertJsonPath('absenceAide', 'Si le médecin n\'est pas arrivé à 09:30, vous pourrez le signaler ici : vous serez remboursé.');
        $this->commePatientRdv()->postJson($this->adresse('consultation.medecin-absent'))->assertForbidden()
            ->assertJsonPath('message', 'Le médecin peut encore arriver : vous pourrez signaler son absence à partir de 09:30.');

        $this->travelTo($this->lundi('09:30'));
        $this->commePatientRdv()->getJson($this->adresse('consultation.fin'))->assertOk()->assertJsonPath('actions', ['medecin_absent']);
        $this->commePatientRdv()->postJson($this->adresse('consultation.medecin-absent'))->assertOk()->assertJsonPath('statut', 'medecin_absent');

        $this->assertSame(StatutRendezVous::AbsenceMedecin, $this->rdv->fresh()->statut);
    }

    public function test_le_patient_ne_signale_plus_d_absence_une_fois_le_medecin_arrive(): void
    {
        $this->medecinOuvreLaPage();
        $this->travelTo($this->lundi('09:25'));
        $this->arrivee()->assertOk();
        $this->travelTo($this->lundi('09:40'));

        $this->commePatientRdv()->postJson($this->adresse('consultation.medecin-absent'))->assertForbidden()
            ->assertJsonPath('message', 'Le médecin a noté son arrivée chez vous : ce n\'est pas une absence.');
        $this->assertSame(StatutConsultation::EnCours, Consultation::sole()->statut);
    }

    public function test_un_retard_tolere_mal_regle_ne_descend_pas_sous_celui_de_la_video(): void
    {
        // Réglage erroné (négatif, zéro) : jamais d'absence déclarée avant les 10 minutes de la vidéo.
        config(['doc-and-i.domicile.retard_absence_minutes' => -5]);
        $this->medecinOuvreLaPage();
        $this->travelTo($this->lundi('09:05'));
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.patient-absent'))->assertForbidden()
            ->assertJsonPath('message', 'L\'absence se constate 10 minutes après l\'heure du rendez-vous, à partir de 09:10.');
        $this->commePatientRdv()->postJson($this->adresse('consultation.medecin-absent'))->assertForbidden();

        $this->travelTo($this->lundi('09:10'));
        $this->commeMedecinRdv()->postJson($this->adresse('personnel.medecin.consultation.patient-absent'))->assertOk()->assertJsonPath('statut', 'patient_absent');
    }

    public function test_l_aide_du_medecin_parle_de_l_absence_du_patient(): void
    {
        $this->medecinOuvreLaPage();
        $this->travelTo($this->lundi('09:02'));

        $this->commeMedecinRdv()->getJson($this->adresse('personnel.medecin.consultation.fin'))->assertOk()
            ->assertJsonPath('absenceAide', 'Si le patient n\'est pas là, vous pourrez noter son absence à partir de 09:30.');
    }

    // --- Fermeture (tâche planifiée) -----------------------------------------------------------------------

    public function test_a_la_fermeture_une_arrivee_jamais_notee_est_une_absence_du_medecin(): void
    {
        $this->medecinOuvreLaPage();
        $this->travelTo($this->lundi('10:21'));

        $this->assertSame(1, app(FinConsultation::class)->constaterLesSallesFermees()['medecin_absent']);
        $this->assertSame(StatutRendezVous::AbsenceMedecin, $this->rdv->fresh()->statut);
    }

    public function test_a_la_fermeture_une_visite_assez_longue_est_terminee(): void
    {
        $this->medecinOuvreLaPage();
        $this->travelTo($this->lundi('09:05'));
        $this->arrivee()->assertOk();
        $this->travelTo($this->lundi('10:21'));

        $this->assertSame(1, app(FinConsultation::class)->constaterLesSallesFermees()['terminees']);
        $this->assertSame(StatutRendezVous::Termine, $this->rdv->fresh()->statut);
        $this->assertContains('MEDIHOME : consultation terminee. Le medecin est-il bien venu ? Repondez dans l\'application.', $this->messages());
    }
}
