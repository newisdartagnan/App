<?php

namespace Tests\Feature\Teleconsultation;

use App\Enums\ModeConsultation;
use App\Enums\MotifRemboursement;
use App\Enums\StatutConsultation;
use App\Enums\StatutRemboursement;
use App\Enums\StatutRendezVous;
use App\Models\Consultation;
use App\Models\Medecin;
use App\Models\Paiement;
use App\Models\Remboursement;
use App\Models\RendezVous;
use App\Models\Reversement;
use App\Models\User;
use App\Services\Teleconsultation\FinConsultation;
use App\Sms\EnvoyeurSms;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Support\EnvoyeurSmsFactice;
use Tests\Support\ParcoursCaisse;
use Tests\Support\ParcoursPaiement;
use Tests\Support\ParcoursRendezVous;
use Tests\Support\PersonnelDeTest;
use Tests\TestCase;

/**
 * Confirmation « j'ai bien été appelé » : après une consultation par
 * téléphone terminée, le patient confirme ou conteste l'appel, une fois,
 * dans les 72 heures. Les honoraires du médecin attendent sa réponse (ou la
 * fin du délai : le silence vaut accord) ; une contestation les bloque
 * jusqu'à la décision de la caisse : maintenir les honoraires, ou demander
 * le remboursement du patient (validé par un second agent, PAY-07).
 */
class ConfirmationAppelTest extends TestCase
{
    use ParcoursCaisse, ParcoursPaiement, ParcoursRendezVous, PersonnelDeTest, RefreshDatabase;

    private Medecin $medecinTel;

    private Paiement $paiement;

    private RendezVous $rdv;

    private User $patientTel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        config(['doc-and-i.paiement.commission_pourcent' => '10']);
        $this->voyagerAuLundi();
        $this->medecinTel = $this->medecinActive();
        // Lundi 7 décembre 09:00 : 10 USD encaissés, consultation par téléphone terminée à 09:20.
        $this->paiement = $this->paiementEncaisse($this->medecinTel, '10.00');
        $this->rdv = $this->paiement->rendezVous;
        $this->rdv->forceFill(['mode' => ModeConsultation::Telephone, 'statut' => StatutRendezVous::Termine])->save();
        $this->patientTel = $this->rdv->patient;
        (new Consultation)->forceFill([
            'id' => (string) Str::uuid(), 'rendez_vous_id' => $this->rdv->id, 'statut' => StatutConsultation::Terminee,
            'medecin_rejoint_le' => $this->lundi('08:58'), 'debut_le' => $this->lundi('09:01'), 'ensemble_le' => $this->lundi('09:01'),
            'fin_le' => $this->lundi('09:20'), 'secondes_ensemble' => 1140,
        ])->save();
        $this->travelTo($this->lundi('10:00'));
    }

    private function repondre(string $reponse, ?User $qui = null): TestResponse
    {
        return $this->actingAs($qui ?? $this->patientTel)->post(route('rdv.appel.repondre', $this->rdv), ['reponse' => $reponse]);
    }

    private function preparerReversement(): TestResponse
    {
        return $this->commePersonnel($this->personnelActive('caisse'))->post(route('personnel.caisse.reversements.preparer'), [
            'medecin' => $this->medecinTel->id, 'debut' => '2026-12-01', 'fin' => '2026-12-07',
        ]);
    }

    // --- Réponse du patient --------------------------------------------------------------------------

    public function test_la_page_du_rendez_vous_pose_la_question_puis_montre_la_reponse(): void
    {
        $this->actingAs($this->patientTel)->get(route('rdv.voir', $this->rdv))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('confirmationAppel.question', true)->where('confirmationAppel.reponse', null));

        $this->repondre('confirme')->assertRedirect()->assertSessionHas('succes', 'Merci : nous avons noté que le médecin vous a bien appelé.');

        $this->actingAs($this->patientTel)->get(route('rdv.voir', $this->rdv))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('confirmationAppel.question', false)
                ->where('confirmationAppel.reponse', 'Vous avez confirmé avoir été appelé.'));
        $c = Consultation::sole();
        $this->assertSame('confirme', $c->appel_confirmation);
        $this->assertTrue($c->appel_confirmation_le->equalTo($this->lundi('10:00')));
    }

    public function test_une_seule_reponse_double_envoi_et_changement_d_avis_refuses(): void
    {
        $this->repondre('conteste')->assertSessionHasNoErrors();
        $this->repondre('conteste')->assertSessionHasErrors('appel');
        $this->repondre('confirme')->assertSessionHasErrors('appel');

        $this->assertSame('conteste', Consultation::sole()->appel_confirmation);
    }

    public function test_la_reponse_est_validee(): void
    {
        foreach (['', 'peut-etre', null] as $invalide) {
            $this->repondre((string) $invalide)->assertSessionHasErrors('reponse');
        }
        $this->assertNull(Consultation::sole()->appel_confirmation);
    }

    public function test_seul_le_patient_du_rendez_vous_repond(): void
    {
        $this->repondre('conteste', $this->patient())->assertNotFound();
        $this->commePersonnel($this->medecinTel->user)->post(route('rdv.appel.repondre', $this->rdv), ['reponse' => 'confirme'])->assertForbidden();
        $this->commePersonnel($this->personnelActive('caisse'))->post(route('rdv.appel.repondre', $this->rdv), ['reponse' => 'confirme'])->assertForbidden();

        $this->assertNull(Consultation::sole()->appel_confirmation);
    }

    public function test_pas_de_question_en_video_avant_la_fin_ni_apres_72_heures(): void
    {
        $this->rdv->forceFill(['mode' => ModeConsultation::Video])->save();
        $this->repondre('conteste')->assertSessionHasErrors('appel');

        $this->rdv->forceFill(['mode' => ModeConsultation::Telephone, 'statut' => StatutRendezVous::AbsencePatient])->save();
        $this->repondre('conteste')->assertSessionHasErrors('appel');

        $this->rdv->forceFill(['statut' => StatutRendezVous::Termine])->save();
        $this->travelTo($this->lundi('09:20')->addHours(72)->addMinute());
        $this->repondre('conteste')->assertSessionHasErrors(['appel' => 'Le délai pour répondre (72 heures après la consultation) est passé.']);
        $this->actingAs($this->patientTel)->get(route('rdv.voir', $this->rdv))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('confirmationAppel.question', false));

        $this->assertNull(Consultation::sole()->appel_confirmation);
    }

    public function test_a_la_fin_d_un_appel_le_patient_recoit_un_sms_sans_contenu_medical(): void
    {
        $sms = new EnvoyeurSmsFactice;
        $this->app->instance(EnvoyeurSms::class, $sms);
        $autre = $this->rendezVousExistant($this->medecinTel, $this->patient(), $this->lundi('11:00'));
        $autre->forceFill(['mode' => ModeConsultation::Telephone])->save();
        (new Consultation)->forceFill(['id' => (string) Str::uuid(), 'rendez_vous_id' => $autre->id, 'statut' => StatutConsultation::EnCours,
            'medecin_rejoint_le' => $this->lundi('10:58'), 'debut_le' => $this->lundi('11:00'), 'ensemble_le' => $this->lundi('11:00')])->save();
        $this->travelTo($this->lundi('11:10'));

        app(FinConsultation::class)->terminer($this->medecinTel->user, $autre);

        $this->assertSame([['telephone' => $autre->patient->telephone,
            'message' => 'MEDIHOME : consultation terminee. Le medecin vous a-t-il bien appele ? Repondez dans l\'application.']], $sms->envoyes);
    }

    // --- Honoraires ------------------------------------------------------------------------------------

    public function test_les_honoraires_attendent_la_reponse_ou_la_fin_du_delai(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00', 'Africa/Kinshasa'));
        $this->preparerReversement()->assertSessionHasErrors();
        $this->assertSame(0, Reversement::count(), 'Ni confirmé ni délai écoulé : pas encore reversé.');

        $this->travelTo($this->lundi('09:20')->addHours(72)->addMinute());
        $this->preparerReversement()->assertSessionHasNoErrors();
        $this->assertSame('9.00', (string) Reversement::sole()->montant_net, 'Silence du patient : accord.');
    }

    public function test_un_appel_confirme_est_reverse_tout_de_suite(): void
    {
        $this->repondre('confirme');
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00', 'Africa/Kinshasa'));

        $this->preparerReversement()->assertSessionHasNoErrors();
        $this->assertSame('9.00', (string) Reversement::sole()->montant_net);
    }

    public function test_un_appel_conteste_bloque_les_honoraires_jusqu_a_la_decision_de_la_caisse(): void
    {
        $this->repondre('conteste');
        $this->travelTo(CarbonImmutable::parse('2026-12-20 09:00', 'Africa/Kinshasa'));
        $this->preparerReversement()->assertSessionHasErrors();

        $agent = $this->personnelActive('caisse');
        $this->commePersonnel($agent)->get(route('personnel.caisse.appels-contestes'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Personnel/Caisse/AppelsContestes')
                ->has('contestations', 1)->where('contestations.0.rendezVous', $this->rdv->id));

        $this->commePersonnel($agent)->post(route('personnel.caisse.appels-contestes.traiter', $this->rdv), [
            'decision' => 'maintenir', 'motif' => 'Le médecin a montré le journal d\'appels de son téléphone.',
        ])->assertSessionHasNoErrors();

        $c = Consultation::sole();
        $this->assertSame(['maintenir', $agent->id], [$c->contestation_decision, $c->contestation_traitee_par]);
        $this->preparerReversement()->assertSessionHasNoErrors();
        $this->assertSame('9.00', (string) Reversement::sole()->montant_net);
    }

    public function test_la_caisse_peut_demander_le_remboursement_valide_par_un_second_agent(): void
    {
        $this->repondre('conteste');
        $agent = $this->personnelActive('caisse');

        $this->commePersonnel($agent)->post(route('personnel.caisse.appels-contestes.traiter', $this->rdv), [
            'decision' => 'rembourser', 'motif' => 'Aucun appel vers le patient ce jour-là.',
        ])->assertSessionHasNoErrors();

        $r = Remboursement::sole();
        $this->assertSame([MotifRemboursement::GesteCommercial, StatutRemboursement::AValider, '10.00', $agent->id],
            [$r->motif, $r->statut, (string) $r->montant, $r->demande_par]);
        $this->assertStringContainsString('Appel contesté par le patient', (string) $r->justification);
        $this->assertSame('rembourser', Consultation::sole()->contestation_decision);
    }

    public function test_une_contestation_ne_se_traite_qu_une_fois_par_la_caisse_et_avec_un_motif(): void
    {
        $route = route('personnel.caisse.appels-contestes.traiter', $this->rdv);
        $agent = $this->personnelActive('caisse');

        // Pas encore contestée.
        $this->commePersonnel($agent)->post($route, ['decision' => 'maintenir', 'motif' => 'Vérifié.'])->assertSessionHasErrors('contestation');
        $this->repondre('conteste');

        $this->commePersonnel($agent)->post($route, ['decision' => 'maintenir', 'motif' => ''])->assertSessionHasErrors('motif');
        $this->commePersonnel($agent)->post($route, ['decision' => 'oublier', 'motif' => 'Vérifié.'])->assertSessionHasErrors('decision');
        foreach (['medecin', 'admin_fonctionnel'] as $role) {
            $this->commePersonnel($this->personnelActive($role))->post($route, ['decision' => 'maintenir', 'motif' => 'Vérifié.'])->assertForbidden();
        }
        $this->commePersonnel($this->medecinTel->user)->post($route, ['decision' => 'maintenir', 'motif' => 'Vérifié.'])->assertForbidden();

        $this->commePersonnel($agent)->post($route, ['decision' => 'maintenir', 'motif' => 'Vérifié.'])->assertSessionHasNoErrors();
        $this->commePersonnel($agent)->post($route, ['decision' => 'rembourser', 'motif' => 'Finalement non.'])->assertSessionHasErrors('contestation');
        $this->assertSame(0, Remboursement::count());
    }

    // --- Information du médecin et du patient -----------------------------------------------------------

    public function test_le_medecin_voit_dans_son_agenda_ou_en_est_la_confirmation_de_l_appel(): void
    {
        $etat = function (?string $attendu) {
            $this->commePersonnel($this->medecinTel->user)->get(route('personnel.medecin.agenda'))->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->component('Personnel/Medecin/Agenda')
                    ->where('recentes.0.id', $this->rdv->id)->where('recentes.0.appel', $attendu));
        };

        $etat('En attente de la confirmation du patient');
        $this->repondre('conteste');
        $etat('Appel contesté par le patient : honoraires en attente de la caisse');

        $this->commePersonnel($this->personnelActive('caisse'))->post(route('personnel.caisse.appels-contestes.traiter', $this->rdv), [
            'decision' => 'maintenir', 'motif' => 'Journal d\'appels vérifié.',
        ]);
        $etat('Appel contesté, honoraires maintenus par la caisse');
    }

    public function test_appel_confirme_ou_delai_passe_dans_l_agenda_et_rien_en_video(): void
    {
        $this->repondre('confirme');
        $this->commePersonnel($this->medecinTel->user)->get(route('personnel.medecin.agenda'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('recentes.0.appel', 'Appel confirmé par le patient'));

        Consultation::query()->update(['appel_confirmation' => null, 'appel_confirmation_le' => null]);
        $this->travelTo($this->lundi('09:20')->addHours(73));
        $this->commePersonnel($this->medecinTel->user)->get(route('personnel.medecin.agenda'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('recentes.0.appel', null));

        $this->rdv->forceFill(['mode' => ModeConsultation::Video])->save();
        $this->travelTo($this->lundi('10:00'));
        $this->commePersonnel($this->medecinTel->user)->get(route('personnel.medecin.agenda'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('recentes.0.appel', null));
    }

    public function test_le_patient_est_prevenu_par_sms_de_la_decision_de_la_caisse(): void
    {
        $sms = new EnvoyeurSmsFactice;
        $this->app->instance(EnvoyeurSms::class, $sms);
        $this->repondre('conteste');
        $route = route('personnel.caisse.appels-contestes.traiter', $this->rdv);

        $this->commePersonnel($this->personnelActive('caisse'))->post($route, ['decision' => 'rembourser', 'motif' => 'Aucun appel trouvé.'])->assertSessionHasNoErrors();

        $this->assertSame([['telephone' => $this->patientTel->telephone,
            'message' => 'MEDIHOME : apres verification, votre consultation va etre remboursee. Un SMS vous previendra de l\'envoi.']], $sms->envoyes);
        $this->actingAs($this->patientTel)->get(route('rdv.voir', $this->rdv))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('confirmationAppel.reponse', 'Vous avez signalé ne pas avoir été appelé : après vérification, vous allez être remboursé.'));
    }

    public function test_sms_quand_la_caisse_maintient_les_honoraires(): void
    {
        $sms = new EnvoyeurSmsFactice;
        $this->app->instance(EnvoyeurSms::class, $sms);
        $this->repondre('conteste');

        $this->commePersonnel($this->personnelActive('caisse'))->post(route('personnel.caisse.appels-contestes.traiter', $this->rdv),
            ['decision' => 'maintenir', 'motif' => 'Journal d\'appels vérifié.'])->assertSessionHasNoErrors();

        $this->assertSame('MEDIHOME : apres verification, l\'appel du medecin est confirme. Pour toute question, contactez MEDIHOME.', $sms->envoyes[0]['message'] ?? null);
        $this->actingAs($this->patientTel)->get(route('rdv.voir', $this->rdv))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('confirmationAppel.reponse', 'Vous avez signalé ne pas avoir été appelé : après vérification, l\'appel du médecin a été confirmé.'));
    }
}
