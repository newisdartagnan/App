<?php

namespace Tests\Feature\Dossier;

use App\Enums\StatutRendezVous;
use App\Models\CertificatMedical;
use App\Models\EntreeAccesDossier;
use App\Services\Dossier\CertificatService;
use App\Services\Dossier\DocumentCertificat;
use App\Sms\EnvoyeurSms;
use App\Support\Empreinte;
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
 * Certificats médicaux (demande MediHome, sur le modèle de PRE-01/PRE-03) :
 * attestation de consultation, repos médical, aptitude. Signés, numérotés
 * CM-AAAA-NNNNNN, non modifiables, PDF avec QR code, vérification publique.
 */
class CertificatMedicalTest extends TestCase
{
    use ParcoursConsultation, ParcoursRendezVous, PersonnelDeTest, RefreshDatabase;

    private EnvoyeurSmsFactice $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        // Lundi 7 décembre 2026, 09:05 : consultation en cours.
        $this->preparerConsultation('09:05');
        $this->patientRdv->forceFill(['date_naissance' => '1990-03-15'])->save();
        $this->medecinRdv->forceFill(['numero_ordre' => 'CNOM-12345'])->save();
        $this->sms = new EnvoyeurSmsFactice;
        $this->app->instance(EnvoyeurSms::class, $this->sms);
    }

    public static function repos(array $autres = []): array
    {
        return $autres + ['type' => 'repos', 'date_debut' => '2026-12-07', 'date_fin' => '2026-12-09', 'observations' => null];
    }

    private function emettre(array $donnees = [], $rdv = null): TestResponse
    {
        $rdv ??= $this->rdv;

        return $this->commePersonnel($rdv->medecin->user)->postJson(
            route('personnel.medecin.consultation.certificats.emettre', ['rendezVous' => $rdv->id]),
            $donnees + ['cle' => (string) Str::uuid()] + self::repos(),
        );
    }

    // --- Émission ----------------------------------------------------------------------------------

    public function test_un_certificat_de_repos_est_numerote_scelle_et_porte_un_code_de_verification(): void
    {
        $this->emettre()->assertCreated()
            ->assertJsonPath('certificat.numero', 'CM-2026-000001')
            ->assertJsonPath('certificat.type', 'repos')
            ->assertJsonPath('certificat.jours', 3)
            ->assertJsonPath('message', 'Certificat CM-2026-000001 émis. Le patient est prévenu par SMS.')
            ->assertJsonMissingPath('certificat.code_verification')
            ->assertJsonCount(1, 'certificats')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');

        $c = CertificatMedical::sole();
        $this->assertSame([$this->rdv->id, $this->medecinRdv->id, $this->patientRdv->id], [$c->rendez_vous_id, $c->medecin_id, $c->patient_id]);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{32}$/', $c->code_verification);
        $this->assertTrue($c->signee_le->equalTo($this->lundi('09:05')));

        $patient = trim($this->patientRdv->prenom.' '.mb_strtoupper((string) $this->patientRdv->nom));
        $medecin = 'Dr '.trim($this->medecinRdv->user->prenom.' '.mb_strtoupper((string) $this->medecinRdv->user->nom));
        $this->assertSame(Empreinte::de([
            'numero' => 'CM-2026-000001', 'type' => 'repos', 'rendez_vous_id' => $this->rdv->id,
            'medecin_id' => $this->medecinRdv->id, 'patient_id' => $this->patientRdv->id,
            'consultation_le' => '2026-12-07', 'date_debut' => '2026-12-07', 'date_fin' => '2026-12-09',
            'objet' => null, 'conclusion' => null, 'observations' => null,
            'patient_nom' => $patient, 'patient_naissance' => '1990-03-15', 'medecin_nom' => $medecin, 'medecin_numero_ordre' => 'CNOM-12345',
            'signature_version' => Empreinte::VERSION, 'signee_le' => $this->lundi('09:05')->utc()->format('Y-m-d\TH:i:s\Z'),
        ]), $c->empreinte);
        $this->assertTrue(CertificatService::estAuthentique($c));
    }

    public function test_attestation_de_consultation_et_certificat_d_aptitude(): void
    {
        // Les champs d'un autre type sont ignorés : rien d'inattendu n'entre dans le document signé.
        $this->emettre(['type' => 'consultation', 'objet' => 'Football', 'date_debut' => '2026-12-07'])->assertCreated();
        $this->emettre(['type' => 'aptitude', 'objet' => 'Pratique du football en club', 'conclusion' => 'apte_avec_restrictions',
            'observations' => 'Pas de compétition avant un mois.'])->assertCreated();

        [$attestation, $aptitude] = CertificatMedical::orderBy('numero')->get()->all();
        $this->assertSame(['consultation', null, null, null, null], [$attestation->type, $attestation->objet, $attestation->date_debut, $attestation->date_fin, $attestation->conclusion]);
        $this->assertSame(['aptitude', 'Pratique du football en club', 'apte_avec_restrictions', null], [$aptitude->type, $aptitude->objet, $aptitude->conclusion, $aptitude->date_debut]);
        $this->assertTrue(CertificatService::estAuthentique($attestation));
        $this->assertTrue(CertificatService::estAuthentique($aptitude));
    }

    public function test_les_saisies_sont_validees_selon_le_type(): void
    {
        foreach ([
            ['type' => 'arret_maladie'],
            ['type' => null],
            ['cle' => 'pas-une-cle'],
            // Repos : dates obligatoires, ordonnées, ni antidatées ni trop longues.
            self::repos(['date_debut' => null]),
            self::repos(['date_fin' => 'demain']),
            self::repos(['date_debut' => '2026-12-09', 'date_fin' => '2026-12-08']),
            self::repos(['date_debut' => '2026-12-06']),
            self::repos(['date_debut' => '2026-12-15', 'date_fin' => '2026-12-16']),
            self::repos(['date_fin' => '2026-12-22']),
            // Aptitude : objet et conclusion.
            ['type' => 'aptitude', 'objet' => '', 'conclusion' => 'apte'],
            ['type' => 'aptitude', 'objet' => 'Sport', 'conclusion' => 'peut-etre'],
            ['type' => 'aptitude', 'objet' => "Sport\u{0007}", 'conclusion' => 'apte'],
            self::repos(['observations' => str_repeat('x', 1001)]),
        ] as $invalide) {
            $this->emettre($invalide)->assertStatus(422);
        }

        $this->assertSame(0, CertificatMedical::count());
        $this->assertSame(0, (int) DB::table('compteurs_numerotation')->where('prefixe', 'CM')->value('dernier'), 'Aucun numéro consommé.');
        $this->assertSame([], $this->sms->envoyes);
    }

    public function test_un_repos_de_quinze_jours_est_le_maximum(): void
    {
        $this->emettre(self::repos(['date_fin' => '2026-12-21']))->assertCreated()->assertJsonPath('certificat.jours', 15);
        $this->emettre(self::repos(['date_fin' => '2026-12-22']))->assertStatus(422)
            ->assertJsonPath('errors.date_fin.0', 'Un repos dépasse 15 jours : revoir le patient pour le prolonger.');
    }

    public function test_le_repos_signe_apres_coup_peut_partir_du_jour_de_la_consultation(): void
    {
        $this->rdv->forceFill(['statut' => StatutRendezVous::Termine])->save();
        $this->travelTo($this->lundi('09:00')->addDays(2));

        $this->emettre()->assertCreated();
        $this->assertSame('2026-12-07', CertificatMedical::sole()->consultation_le->format('Y-m-d'));
    }

    public function test_un_double_clic_ne_fait_pas_deux_certificats(): void
    {
        $cle = (string) Str::uuid();

        $premier = $this->emettre(['cle' => $cle])->assertCreated()->json('certificat.id');
        $second = $this->emettre(['cle' => $cle])->assertCreated()->json('certificat.id');

        $this->assertSame($premier, $second);
        $this->assertSame(1, CertificatMedical::count());
        $this->assertCount(1, $this->sms->envoyes);
        $this->emettre()->assertCreated()->assertJsonPath('certificat.numero', 'CM-2026-000002');
    }

    public function test_une_cle_deja_servie_sur_un_autre_rendez_vous_est_refusee(): void
    {
        $cle = (string) Str::uuid();
        $this->emettre(['cle' => $cle])->assertCreated();
        $autre = $this->rendezVousExistant($this->medecinActive(), $this->patient(), $this->lundi('09:00'));

        $this->emettre(['cle' => $cle], $autre)->assertForbidden()->assertJsonPath('message', 'Ce formulaire a déjà servi. Rechargez la page.');
        $this->assertSame(1, CertificatMedical::count());
    }

    public function test_un_certificat_ne_se_modifie_ni_ne_se_supprime(): void
    {
        $this->emettre()->assertCreated();
        $c = CertificatMedical::sole();

        foreach ([fn () => $c->forceFill(['date_fin' => '2026-12-20'])->save(), fn () => $c->delete()] as $tentative) {
            try {
                $tentative();
                $this->fail('Certificat modifié.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        // Le déclencheur en base refuse aussi, même sans passer par le modèle.
        try {
            DB::transaction(fn () => DB::table('certificats_medicaux')->update(['date_fin' => '2026-12-20']));
            $this->fail('Certificat modifié en base.');
        } catch (\Illuminate\Database\QueryException) {
            $this->addToAssertionCount(1);
        }

        $adresse = route('personnel.medecin.consultation.certificats', $this->rdv->id);
        $this->commeMedecinRdv()->putJson($adresse, [])->assertStatus(405);
        $this->commeMedecinRdv()->deleteJson($adresse)->assertStatus(405);
    }

    // --- Accès ---------------------------------------------------------------------------------------

    public function test_seul_le_medecin_de_ce_rendez_vous_emet_et_voit_les_certificats(): void
    {
        $this->emettre()->assertCreated();
        $adresse = route('personnel.medecin.consultation.certificats', $this->rdv->id);
        $saisie = ['cle' => (string) Str::uuid()] + self::repos();

        $confrere = $this->medecinActive()->user;
        $this->commePersonnel($confrere)->getJson($adresse)->assertForbidden();
        $this->commePersonnel($confrere)->postJson($adresse, $saisie)->assertForbidden();
        foreach (['caisse', 'admin_fonctionnel', 'laboratoire'] as $role) {
            $this->commePersonnel($this->personnelActive($role))->getJson($adresse)->assertForbidden();
            $this->commePersonnel($this->personnelActive($role))->postJson($adresse, $saisie)->assertForbidden();
        }
        $this->assertNotSame(201, $this->commePatientRdv()->postJson($adresse, $saisie)->status());
        $this->assertSame(1, CertificatMedical::count());
    }

    public function test_pas_de_certificat_sur_un_rendez_vous_annule_absent_ou_hors_de_la_consultation(): void
    {
        foreach ([StatutRendezVous::AnnuleParPatient, StatutRendezVous::AnnuleParMedecin, StatutRendezVous::Expire,
            StatutRendezVous::AbsenceMedecin, StatutRendezVous::AbsencePatient, StatutRendezVous::EnAttentePaiement] as $statut) {
            $this->rdv->forceFill(['statut' => $statut])->save();
            $this->emettre()->assertForbidden();
        }

        // Confirmé, mais la salle est fermée.
        $this->rdv->forceFill(['statut' => StatutRendezVous::Confirme])->save();
        $this->travelTo($this->lundi('10:21'));
        $this->emettre()->assertForbidden();

        $this->assertSame(0, CertificatMedical::count());
    }

    public function test_la_lecture_par_le_medecin_est_notee_au_journal_des_acces(): void
    {
        $this->emettre()->assertCreated();
        $c = CertificatMedical::sole();

        $this->commeMedecinRdv()->getJson(route('personnel.medecin.consultation.certificats', $this->rdv->id))->assertOk();
        $this->commeMedecinRdv()->get(route('personnel.medecin.certificats.pdf', $c->id))->assertOk();
        $this->commePatientRdv()->get(route('certificats.pdf', $c->id))->assertOk();

        // La réponse à l'émission relit la liste, comme la lecture qui suit.
        $this->assertSame(2, EntreeAccesDossier::where('objet', 'certificats')->where('objet_id', $this->rdv->id)->count());
        $this->assertSame(1, EntreeAccesDossier::where('objet', 'certificat_pdf')->where('objet_id', $c->id)->count());
        $this->assertSame([$this->medecinRdv->user_id], EntreeAccesDossier::pluck('lecteur_id')->unique()->values()->all(), 'Le patient qui lit le sien n\'est pas tracé.');
    }

    // --- SMS (NOT-02) --------------------------------------------------------------------------------

    public function test_le_patient_est_prevenu_par_un_sms_sans_contenu_medical(): void
    {
        $this->emettre()->assertCreated();

        $this->assertSame([['telephone' => $this->patientRdv->telephone, 'message' => 'MEDIHOME : un document vous attend dans votre espace.']], $this->sms->envoyes);
    }

    // --- PDF ------------------------------------------------------------------------------------------

    public function test_le_pdf_montre_le_certificat_sans_ressource_externe_ni_telephone(): void
    {
        $this->emettre(self::repos(['observations' => 'Sorties autorisées.']))->assertCreated();
        $c = CertificatMedical::sole();

        $reponse = $this->commePatientRdv()->get(route('certificats.pdf', $c->id))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->assertDownload('CM-2026-000001.pdf');
        $this->assertStringContainsString('no-store', $reponse->headers->get('Cache-Control'));
        $this->assertStringStartsWith('%PDF', $reponse->getContent());

        $donnees = app(DocumentCertificat::class)->donneesPdf($c);
        $html = view('pdf.certificat', $donnees)->render();
        $patient = trim($this->patientRdv->prenom.' '.mb_strtoupper((string) $this->patientRdv->nom));
        foreach (['MEDI', 'HOME', 'Certificat médical de repos', 'n° CM-2026-000001', 'CNOM-12345', e($patient), '15/03/1990',
            'lundi 7 décembre 2026', 'du 07/12/2026 au 09/12/2026 inclus (3 jours)', 'Sorties autorisées.',
            '/verification-certificat/'.$c->code_verification, 'src="data:image/svg+xml;base64,'] as $attendu) {
            $this->assertStringContainsString($attendu, $html);
        }
        $this->assertStringNotContainsString((string) $this->patientRdv->telephone, $html);
        $this->assertDoesNotMatchRegularExpression('/(src|href)=["\']https?:/i', $html, 'Aucune ressource externe.');
    }

    public function test_le_pdf_est_reserve_au_patient_et_au_medecin_du_certificat(): void
    {
        $this->emettre()->assertCreated();
        $c = CertificatMedical::sole();

        $this->actingAs($this->patient())->get(route('certificats.pdf', $c->id))->assertNotFound();
        $this->commePersonnel($this->medecinActive()->user)->get(route('personnel.medecin.certificats.pdf', $c->id))->assertNotFound();
        foreach (['caisse', 'admin_fonctionnel'] as $role) {
            $this->commePersonnel($this->personnelActive($role))->get(route('personnel.medecin.certificats.pdf', $c->id))->assertForbidden();
        }

        // La relation de soin cesse (absence constatée après coup) : plus servi au médecin ; le patient garde le sien.
        $this->rdv->forceFill(['statut' => StatutRendezVous::AbsencePatient])->save();
        $this->commeMedecinRdv()->get(route('personnel.medecin.certificats.pdf', $c->id))->assertNotFound();
        $this->commePatientRdv()->get(route('certificats.pdf', $c->id))->assertOk();
    }

    public function test_un_changement_de_profil_apres_l_emission_ne_change_pas_le_certificat(): void
    {
        $this->emettre()->assertCreated();
        $c = CertificatMedical::sole();
        $avant = app(DocumentCertificat::class)->donneesPdf($c->fresh());

        $this->patientRdv->forceFill(['prenom' => 'Autre', 'nom' => 'Personne', 'date_naissance' => '2001-01-01'])->save();
        $this->medecinRdv->forceFill(['numero_ordre' => 'CNOM-99999'])->save();

        $apres = app(DocumentCertificat::class)->donneesPdf($c->fresh());
        foreach (['medecin', 'numeroOrdre', 'patient', 'naissance'] as $cle) {
            $this->assertSame($avant[$cle], $apres[$cle], $cle);
        }
        $this->assertSame('authentique', app(DocumentCertificat::class)->verifier($c->code_verification)['statut']);
    }

    // --- Vérification publique -----------------------------------------------------------------------

    public function test_la_verification_publique_montre_le_certificat_et_le_patient_par_ses_initiales(): void
    {
        $this->emettre()->assertCreated();
        $c = CertificatMedical::sole();
        auth()->logout();

        $reponse = $this->get(route('certificat.verification', $c->code_verification))->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Dossier/VerificationCertificat')
                ->where('verification.statut', 'authentique')
                ->where('verification.numero', 'CM-2026-000001')
                ->where('verification.type', 'Certificat médical de repos')
                ->where('verification.periode', 'du 07/12/2026 au 09/12/2026 inclus (3 jours)')
                ->where('verification.numeroOrdre', 'CNOM-12345')
                ->where('verification.patient', DocumentCertificat::initiales($this->patientRdv->prenom, $this->patientRdv->nom)));
        $this->assertStringContainsString('no-store', $reponse->headers->get('Cache-Control'));
        $this->assertStringNotContainsString((string) $this->patientRdv->nom, $reponse->getContent());
    }

    public function test_un_certificat_altere_en_base_est_signale(): void
    {
        $this->emettre()->assertCreated();
        $c = CertificatMedical::sole();
        // Altération directe en base (déclencheur contourné, comme le ferait un propriétaire des tables).
        DB::statement('ALTER TABLE certificats_medicaux DISABLE TRIGGER USER');
        DB::table('certificats_medicaux')->update(['date_fin' => '2026-12-30']);
        DB::statement('ALTER TABLE certificats_medicaux ENABLE TRIGGER USER');

        $this->assertSame('altere', app(DocumentCertificat::class)->verifier($c->code_verification)['statut']);
    }

    public function test_un_code_inconnu_ou_mal_forme_recoit_une_reponse_neutre(): void
    {
        foreach ([Str::random(32), 'court', str_repeat('a', 64)] as $code) {
            $this->get(route('certificat.verification', $code))->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->component('Dossier/VerificationCertificat')->where('verification', null));
        }
    }

    // --- Mes certificats ------------------------------------------------------------------------------

    public function test_mes_certificats_ne_montre_que_les_siens_sans_code_de_verification(): void
    {
        $this->emettre()->assertCreated();
        $autre = $this->rendezVousExistant($this->medecinActive(), $this->patient(), $this->lundi('09:00'));
        $this->emettre([], $autre)->assertCreated();

        $reponse = $this->commePatientRdv()->get(route('certificats.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Dossier/MesCertificats')
                ->has('certificats', 1)
                ->where('certificats.0.numero', 'CM-2026-000001')
                ->where('certificats.0.type', 'Certificat médical de repos'));
        $this->assertStringNotContainsString(CertificatMedical::where('numero', 'CM-2026-000001')->value('code_verification'), $reponse->getContent());

        foreach (['caisse', 'medecin'] as $role) {
            $this->assertNotSame(200, $this->commePersonnel($this->personnelActive($role))->get(route('certificats.index'))->status());
        }
    }
}
