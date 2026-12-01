<?php

namespace Tests\Feature\Dossier;

use App\Enums\StatutRendezVous;
use App\Models\CertificatMedical;
use App\Models\EntreeAccesDossier;
use App\Models\ResumeConsultation;
use App\Services\Dossier\ResumeService;
use App\Sms\EnvoyeurSms;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use LogicException;
use Tests\Support\EnvoyeurSmsFactice;
use Tests\Support\ParcoursConsultation;
use Tests\Support\ParcoursRendezVous;
use Tests\Support\PersonnelDeTest;
use Tests\TestCase;

/**
 * Résumé de fin de consultation pour le patient : ce qui a été fait, quoi
 * faire, quand revenir. Rédigé et signé par le médecin du rendez-vous, non
 * modifiable (une correction est un nouveau résumé), lu par le patient sur
 * la page de son rendez-vous avec les documents émis.
 */
class ResumeConsultationTest extends TestCase
{
    use ParcoursConsultation, ParcoursRendezVous, PersonnelDeTest, RefreshDatabase;

    private EnvoyeurSmsFactice $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->preparerConsultation('09:05');
        $this->sms = new EnvoyeurSmsFactice;
        $this->app->instance(EnvoyeurSms::class, $this->sms);
    }

    public static function saisie(array $autres = []): array
    {
        return $autres + [
            'synthese' => 'Nous avons parlé de votre fièvre. Elle vient sans doute d\'un rhume.',
            'conseils' => 'Buvez beaucoup d\'eau. Prenez les médicaments de l\'ordonnance.',
            'signes_alerte' => 'Allez aux urgences si vous avez du mal à respirer.',
            'controle' => 'Dans 7 jours si la fièvre continue.',
        ];
    }

    private function envoyer(array $donnees = [], $rdv = null): TestResponse
    {
        $rdv ??= $this->rdv;

        return $this->commePersonnel($rdv->medecin->user)->postJson(
            route('personnel.medecin.consultation.resumes.envoyer', ['rendezVous' => $rdv->id]),
            $donnees + ['cle' => (string) Str::uuid()] + self::saisie(),
        );
    }

    public function test_le_medecin_envoie_un_resume_signe_et_le_patient_est_prevenu(): void
    {
        $this->envoyer()->assertCreated()
            ->assertJsonPath('message', 'Résumé envoyé au patient.')
            ->assertJsonPath('resumes.0.synthese', self::saisie()['synthese'])
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');

        $r = ResumeConsultation::sole();
        $this->assertSame([$this->rdv->id, $this->medecinRdv->id, $this->patientRdv->id], [$r->rendez_vous_id, $r->medecin_id, $r->patient_id]);
        $this->assertTrue($r->signe_le->equalTo($this->lundi('09:05')));
        $this->assertTrue(ResumeService::estAuthentique($r));
        $this->assertSame([['telephone' => $this->patientRdv->telephone, 'message' => 'MEDIHOME : un document vous attend dans votre espace.']], $this->sms->envoyes);
    }

    public function test_seule_la_synthese_est_obligatoire_et_les_textes_sont_bornes(): void
    {
        $this->envoyer(['conseils' => '', 'signes_alerte' => null, 'controle' => '  '])->assertCreated();
        $r = ResumeConsultation::sole();
        $this->assertSame([null, null, null], [$r->conseils, $r->signes_alerte, $r->controle]);

        foreach ([
            ['synthese' => ''],
            ['synthese' => 'Court'],
            ['synthese' => str_repeat('x', 3001)],
            ['conseils' => str_repeat('x', 3001)],
            ['signes_alerte' => str_repeat('x', 1001)],
            ['controle' => str_repeat('x', 201)],
            ['controle' => "demain\u{0007}"],
            ['cle' => 'pas-une-cle'],
        ] as $invalide) {
            $this->envoyer($invalide)->assertStatus(422);
        }
        $this->assertSame(1, ResumeConsultation::count());
    }

    public function test_un_double_clic_ne_fait_pas_deux_resumes(): void
    {
        $cle = (string) Str::uuid();
        $this->envoyer(['cle' => $cle])->assertCreated();
        $this->envoyer(['cle' => $cle])->assertCreated();

        $this->assertSame(1, ResumeConsultation::count());
        $this->assertCount(1, $this->sms->envoyes);
    }

    public function test_un_resume_ne_se_modifie_pas_une_correction_est_un_nouveau_resume(): void
    {
        $this->envoyer()->assertCreated();
        $r = ResumeConsultation::sole();

        foreach ([fn () => $r->forceFill(['synthese' => 'Autre texte modifié'])->save(), fn () => $r->delete()] as $tentative) {
            try {
                $tentative();
                $this->fail('Résumé modifié.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        try {
            DB::transaction(fn () => DB::table('resumes_consultation')->delete());
            $this->fail('Résumé supprimé en base.');
        } catch (\Illuminate\Database\QueryException) {
            $this->addToAssertionCount(1);
        }

        $this->envoyer(['synthese' => 'Correction : la fièvre vient d\'une angine.'])->assertCreated()->assertJsonCount(2, 'resumes');
    }

    public function test_seul_le_medecin_de_ce_rendez_vous_ecrit_et_lit_les_resumes(): void
    {
        $adresse = route('personnel.medecin.consultation.resumes', $this->rdv->id);
        $corps = ['cle' => (string) Str::uuid()] + self::saisie();

        $this->commePersonnel($this->medecinActive()->user)->postJson($adresse, $corps)->assertForbidden();
        $this->commePersonnel($this->medecinActive()->user)->getJson($adresse)->assertForbidden();
        foreach (['caisse', 'admin_fonctionnel'] as $role) {
            $this->commePersonnel($this->personnelActive($role))->postJson($adresse, $corps)->assertForbidden();
        }
        $this->assertNotSame(201, $this->commePatientRdv()->postJson($adresse, $corps)->status());
        $this->assertSame(0, ResumeConsultation::count());

        $this->commeMedecinRdv()->getJson($adresse)->assertOk()->assertJsonPath('redigeable', true);
        $this->assertSame(1, EntreeAccesDossier::where('objet', 'resumes')->count());
    }

    public function test_pas_de_resume_sur_un_rendez_vous_annule_ou_hors_de_la_consultation(): void
    {
        foreach ([StatutRendezVous::AnnuleParPatient, StatutRendezVous::Expire, StatutRendezVous::AbsencePatient, StatutRendezVous::EnAttentePaiement] as $statut) {
            $this->rdv->forceFill(['statut' => $statut])->save();
            $this->envoyer()->assertForbidden();
        }
        $this->rdv->forceFill(['statut' => StatutRendezVous::Confirme])->save();
        $this->travelTo($this->lundi('10:21'));
        $this->envoyer()->assertForbidden();

        // Terminé : le résumé s'écrit après coup.
        $this->rdv->forceFill(['statut' => StatutRendezVous::Termine])->save();
        $this->envoyer()->assertCreated();
    }

    public function test_le_patient_lit_ses_resumes_et_ses_documents_sur_la_page_du_rendez_vous(): void
    {
        $this->envoyer()->assertCreated();
        $this->commeMedecinRdv()->postJson(route('personnel.medecin.consultation.certificats.emettre', $this->rdv->id),
            ['cle' => (string) Str::uuid(), 'type' => 'consultation'])->assertCreated();

        $this->commePatientRdv()->get(route('rdv.voir', $this->rdv->id))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('RendezVous/Detail')
                ->has('apres.resumes', 1)
                ->where('apres.resumes.0.synthese', self::saisie()['synthese'])
                ->where('apres.resumes.0.signesAlerte', self::saisie()['signes_alerte'])
                ->has('apres.certificats', 1)
                ->where('apres.certificats.0.numero', CertificatMedical::sole()->numero)
                ->has('apres.ordonnances', 0));

        // Un autre patient ne voit pas ce rendez-vous.
        $this->actingAs($this->patient())->get(route('rdv.voir', $this->rdv->id))->assertNotFound();
    }
}
