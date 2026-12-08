<?php

namespace Tests\Feature\Teleconsultation;

use App\Enums\ModeConsultation;
use App\Enums\StatutConsultation;
use App\Enums\StatutRendezVous;
use App\Models\Consultation;
use App\Models\Medecin;
use App\Models\Paiement;
use App\Models\Remboursement;
use App\Models\RendezVous;
use App\Models\Reversement;
use App\Models\User;
use App\Sms\EnvoyeurSms;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Support\EnvoyeurSmsFactice;
use Tests\Support\ParcoursCaisse;
use Tests\Support\ParcoursDomicile;
use Tests\Support\ParcoursPaiement;
use Tests\Support\ParcoursRendezVous;
use Tests\Support\PersonnelDeTest;
use Tests\TestCase;

/**
 * « Le médecin est-il bien venu ? » : à domicile comme au téléphone, seule
 * la parole du médecin prouve la consultation. Le patient confirme ou
 * conteste, une fois, dans les 72 heures : la consultation terminée, mais
 * aussi l'absence que le médecin a notée (« j'étais là »). Les honoraires
 * attendent sa réponse ou la fin du délai ; une contestation attend la
 * décision de la caisse. En vidéo, la présence se mesure : rien à demander.
 */
class ConfirmationVisiteTest extends TestCase
{
    use ParcoursCaisse, ParcoursDomicile, ParcoursPaiement, ParcoursRendezVous, PersonnelDeTest, RefreshDatabase;

    private Medecin $medecinDom;

    private Paiement $paiement;

    private RendezVous $rdv;

    private User $patientDom;

    private EnvoyeurSmsFactice $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        config(['doc-and-i.paiement.commission_pourcent' => '10']);
        $this->sms = new EnvoyeurSmsFactice;
        $this->app->instance(EnvoyeurSms::class, $this->sms);
        $this->voyagerAuLundi();
        $this->medecinDom = $this->medecinActive();
        // Lundi 7 décembre 09:00 : visite à domicile payée 15 USD (dont 5 de déplacement), terminée à 09:30.
        $this->paiement = $this->paiementEncaisse($this->medecinDom, '15.00');
        $this->rdv = $this->paiement->rendezVous;
        $this->patientDom = $this->rdv->patient;
        $this->issue(ModeConsultation::Domicile, StatutRendezVous::Termine, StatutConsultation::Terminee);
        $this->travelTo($this->lundi('10:00'));
    }

    /** Issue de la consultation (lundi 09:00), posée en base. */
    private function issue(ModeConsultation $mode, StatutRendezVous $statutRdv, StatutConsultation $statut): void
    {
        $this->rdv->forceFill(['mode' => $mode, 'statut' => $statutRdv] + ($mode === ModeConsultation::Domicile
            ? ['domicile_commune' => 'Gombe', 'domicile_adresse' => self::ADRESSE, 'frais_deplacement' => '5.00']
            : ['domicile_commune' => null, 'domicile_adresse' => null, 'domicile_repere' => null, 'frais_deplacement' => null]))->save();
        Consultation::where('rendez_vous_id', $this->rdv->id)->delete();
        $commencee = $statut === StatutConsultation::Terminee;
        (new Consultation)->forceFill([
            'id' => (string) Str::uuid(), 'rendez_vous_id' => $this->rdv->id, 'statut' => $statut,
            'medecin_rejoint_le' => $this->lundi('08:50'),
            'debut_le' => $commencee ? $this->lundi('09:05') : null, 'ensemble_le' => $commencee ? $this->lundi('09:05') : null,
            'fin_le' => $this->lundi('09:30'), 'secondes_ensemble' => $commencee ? 1500 : 0,
        ])->save();
    }

    private function repondre(string $reponse): TestResponse
    {
        return $this->actingAs($this->patientDom)->post(route('rdv.appel.repondre', $this->rdv), ['reponse' => $reponse]);
    }

    private function preparerReversement(): TestResponse
    {
        return $this->commePersonnel($this->personnelActive('caisse'))->post(route('personnel.caisse.reversements.preparer'), [
            'medecin' => $this->medecinDom->id, 'debut' => '2026-12-01', 'fin' => '2026-12-07',
        ]);
    }

    private function page(): TestResponse
    {
        return $this->actingAs($this->patientDom)->get(route('rdv.voir', $this->rdv))->assertOk();
    }

    // --- Visite terminée -----------------------------------------------------------------------------------

    public function test_le_patient_confirme_la_venue_du_medecin(): void
    {
        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('confirmationAppel.question', true)
            ->where('confirmationAppel.titre', 'Le médecin est-il bien venu chez vous ?')
            ->where('confirmationAppel.oui', 'Oui, il est bien venu')
            ->where('confirmationAppel.non', 'Non, il n\'est pas venu'));

        $this->repondre('confirme')->assertRedirect()->assertSessionHas('succes', 'Merci : nous avons noté que le médecin est bien venu.');

        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('confirmationAppel.question', false)
            ->where('confirmationAppel.reponse', 'Vous avez confirmé la venue du médecin.'));
        $this->assertSame('confirme', Consultation::sole()->appel_confirmation);
    }

    public function test_les_honoraires_d_une_visite_attendent_la_reponse_ou_la_fin_du_delai(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00', 'Africa/Kinshasa'));
        $this->preparerReversement()->assertSessionHasErrors();
        $this->assertSame(0, Reversement::count());

        $this->travelTo($this->lundi('09:30')->addHours(72)->addMinute());
        $this->preparerReversement()->assertSessionHasNoErrors();
        $this->assertSame('13.50', (string) Reversement::sole()->montant_net, 'Frais de déplacement compris, commission de 10 %.');
    }

    public function test_une_venue_contestee_va_a_la_caisse_qui_peut_rembourser(): void
    {
        $this->repondre('conteste')->assertSessionHas('succes', 'Merci de nous avoir prévenus. La caisse vérifie et vous tiendra informé ; vous pourrez être remboursé.');
        $agent = $this->personnelActive('caisse');

        $this->commePersonnel($agent)->get(route('personnel.caisse.appels-contestes'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Personnel/Caisse/AppelsContestes')
                ->has('contestations', 1)
                ->where('contestations.0.rendezVous', $this->rdv->id)
                ->where('contestations.0.mode', 'À domicile')
                ->where('contestations.0.conteste', 'La venue du médecin')
                ->where('contestations.0.declareLe', '09:05'));

        $this->commePersonnel($agent)->post(route('personnel.caisse.appels-contestes.traiter', $this->rdv), [
            'decision' => 'rembourser', 'motif' => 'Le médecin ne justifie pas son déplacement.',
        ])->assertSessionHasNoErrors();

        $r = Remboursement::sole();
        $this->assertSame('15.00', (string) $r->montant, 'Frais de déplacement compris.');
        $this->assertStringStartsWith('Venue contestée par le patient : ', (string) $r->justification);
        $this->assertSame('MEDIHOME : apres verification, votre consultation va etre remboursee. Un SMS vous previendra de l\'envoi.', end($this->sms->envoyes)['message']);
        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('confirmationAppel.reponse', 'Vous avez signalé que le médecin n\'est pas venu : après vérification, vous allez être remboursé.'));
    }

    public function test_venue_maintenue_par_la_caisse(): void
    {
        $this->repondre('conteste');

        $this->commePersonnel($this->personnelActive('caisse'))->post(route('personnel.caisse.appels-contestes.traiter', $this->rdv),
            ['decision' => 'maintenir', 'motif' => 'Le voisin confirme le passage du médecin.'])->assertSessionHasNoErrors();

        $this->assertSame('MEDIHOME : apres verification, la venue du medecin est confirmee. Pour toute question, contactez MEDIHOME.', end($this->sms->envoyes)['message']);
        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('confirmationAppel.reponse', 'Vous avez signalé que le médecin n\'est pas venu : après vérification, sa venue a été confirmée.'));
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00', 'Africa/Kinshasa'));
        $this->preparerReversement()->assertSessionHasNoErrors();
    }

    public function test_le_medecin_suit_la_confirmation_de_sa_visite_dans_l_agenda(): void
    {
        $etat = fn (?string $attendu) => $this->commePersonnel($this->medecinDom->user)->get(route('personnel.medecin.agenda'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('recentes.0.id', $this->rdv->id)->where('recentes.0.appel', $attendu));

        $etat('En attente de la confirmation du patient');
        $this->repondre('confirme');
        $etat('Venue confirmée par le patient');
    }

    // --- Absence notée par le médecin ----------------------------------------------------------------------

    public function test_le_patient_conteste_l_absence_notee_par_le_medecin(): void
    {
        $this->issue(ModeConsultation::Domicile, StatutRendezVous::AbsencePatient, StatutConsultation::PatientAbsent);

        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('confirmationAppel.question', true)
            ->where('confirmationAppel.titre', 'Le médecin a noté que vous n\'étiez pas là. Est-ce exact ?')
            ->where('confirmationAppel.oui', 'Oui, c\'est exact')
            ->where('confirmationAppel.non', 'Non, j\'étais là'));

        $this->repondre('conteste')->assertSessionHasNoErrors();
        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('confirmationAppel.reponse', 'Vous avez signalé que vous étiez là : la caisse vérifie et vous tiendra informé.'));

        // Les honoraires attendent la caisse, même après le délai.
        $this->travelTo(CarbonImmutable::parse('2026-12-20 09:00', 'Africa/Kinshasa'));
        $this->preparerReversement()->assertSessionHasErrors();

        $agent = $this->personnelActive('caisse');
        $this->commePersonnel($agent)->get(route('personnel.caisse.appels-contestes'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('contestations.0.conteste', 'L\'absence du patient')->where('contestations.0.declareLe', '09:30'));
        $this->commePersonnel($agent)->post(route('personnel.caisse.appels-contestes.traiter', $this->rdv),
            ['decision' => 'maintenir', 'motif' => 'Le médecin a appelé le patient sur place, sans réponse.'])->assertSessionHasNoErrors();

        $this->assertSame('MEDIHOME : apres verification, votre absence au rendez-vous est confirmee. Pour toute question, contactez MEDIHOME.', end($this->sms->envoyes)['message']);
        $this->preparerReversement()->assertSessionHasNoErrors();
    }

    public function test_absence_acceptee_par_le_patient_les_honoraires_suivent(): void
    {
        $this->issue(ModeConsultation::Domicile, StatutRendezVous::AbsencePatient, StatutConsultation::PatientAbsent);

        $this->repondre('confirme')->assertSessionHas('succes', 'Merci pour votre réponse.');
        $this->page()->assertInertia(fn (AssertableInertia $page) => $page->where('confirmationAppel.reponse', 'Vous avez confirmé votre absence.'));
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00', 'Africa/Kinshasa'));
        $this->preparerReversement()->assertSessionHasNoErrors();
    }

    public function test_au_telephone_l_absence_notee_par_le_medecin_se_conteste_aussi(): void
    {
        $this->issue(ModeConsultation::Telephone, StatutRendezVous::AbsencePatient, StatutConsultation::PatientAbsent);

        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('confirmationAppel.titre', 'Le médecin a noté que vous n\'avez pas répondu à son appel. Est-ce exact ?')
            ->where('confirmationAppel.non', 'Non, il ne m\'a pas appelé'));

        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00', 'Africa/Kinshasa'));
        $this->preparerReversement()->assertSessionHasErrors();
    }

    public function test_en_video_une_absence_du_patient_ne_pose_pas_de_question_et_reste_payee(): void
    {
        $this->issue(ModeConsultation::Video, StatutRendezVous::AbsencePatient, StatutConsultation::PatientAbsent);

        $this->page()->assertInertia(fn (AssertableInertia $page) => $page->where('confirmationAppel', null));
        $this->repondre('conteste')->assertSessionHasErrors('appel');
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00', 'Africa/Kinshasa'));
        $this->preparerReversement()->assertSessionHasNoErrors();
    }

    public function test_pas_de_question_pour_une_visite_annulee_ou_un_medecin_absent(): void
    {
        $this->issue(ModeConsultation::Domicile, StatutRendezVous::AbsenceMedecin, StatutConsultation::MedecinAbsent);

        $this->page()->assertInertia(fn (AssertableInertia $page) => $page->where('confirmationAppel', null));
        $this->repondre('confirme')->assertSessionHasErrors('appel');
    }
}
