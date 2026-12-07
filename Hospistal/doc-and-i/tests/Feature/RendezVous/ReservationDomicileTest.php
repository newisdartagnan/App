<?php

namespace Tests\Feature\RendezVous;

use App\Enums\ModeConsultation;
use App\Enums\StatutRendezVous;
use App\Models\DemandeConsultation;
use App\Models\Medecin;
use App\Models\RendezVous;
use App\Models\TypeConsultation;
use App\Models\User;
use App\Services\Paiement\FacturationService;
use App\Services\RendezVous\CreneauxService;
use App\Services\RendezVous\RappelsService;
use App\Services\RendezVous\ReservationRefusee;
use App\Services\RendezVous\ReservationService;
use App\Services\RendezVous\VisiteDomicile;
use App\Sms\EnvoyeurSms;
use Database\Seeders\RolesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Support\EnvoyeurSmsFactice;
use Tests\Support\ParcoursDomicile;
use Tests\Support\ParcoursPaiement;
use Tests\Support\ParcoursRendezVous;
use Tests\Support\PersonnelDeTest;
use Tests\TestCase;

/**
 * Mode « à domicile », réservation : le médecin doit se déplacer (choix de
 * l'administration), la commune du patient doit être desservie ; ses frais
 * de déplacement s'ajoutent au prix de la consultation (même devise), figés
 * à la réservation (RG-13). L'agenda du médecin garde libre le temps du
 * trajet avant et après chaque visite. L'adresse est chiffrée en base et ne
 * se montre qu'au patient et au médecin du rendez-vous confirmé.
 */
class ReservationDomicileTest extends TestCase
{
    use ParcoursDomicile, ParcoursPaiement, ParcoursRendezVous, PersonnelDeTest, RefreshDatabase;

    private User $patientDom;

    private Medecin $medecinDom;

    private TypeConsultation $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        config(['doc-and-i.domicile.trajet_minutes' => 30]);
        $this->voyagerAuLundi('07:00');
        $this->patientDom = $this->patient();
        $this->medecinDom = $this->seDeplace($this->medecin([[1, '09:00', '12:00']]));
        $this->type = $this->typeConsultation($this->medecinDom, '20.00', 20);
        $this->zone('Gombe', '5.00');
    }

    private function reserver(DemandeConsultation $demande, string $heure = '10:00', array $surcharge = [], ?Medecin $medecin = null): TestResponse
    {
        $medecin ??= $this->medecinDom;

        return $this->actingAs($this->patientDom)
            ->from(route('rdv.demande.creneaux', [$demande, 'type' => $this->type->id, 'medecin' => $medecin->id]))
            ->post(route('rdv.demande.reserver', $demande), array_merge([
                'medecin_id' => $medecin->id,
                'type_consultation_id' => $this->type->id,
                'debut' => $this->lundi($heure)->toIso8601String(),
                'mode' => 'domicile',
                'commune' => 'Gombe',
                'adresse' => self::ADRESSE,
                'repere' => self::REPERE,
            ], $surcharge));
    }

    /** Créneaux du lundi 7 décembre (l'horizon de 14 jours donne aussi le lundi suivant). */
    private function creneauxDomicile(?Medecin $medecin = null): array
    {
        return $this->duLundi(app(CreneauxService::class)->creneaux($medecin ?? $this->medecinDom, $this->type, null, true));
    }

    private function duLundi(array $creneaux): array
    {
        return array_values(array_filter($this->heures($creneaux), fn (string $heure) => str_starts_with($heure, '2026-12-07')));
    }

    // --- Réservation -----------------------------------------------------------------------------------

    public function test_les_frais_de_deplacement_de_la_commune_s_ajoutent_au_prix(): void
    {
        $this->reserver($demande = $this->demande($this->patientDom))->assertRedirect()->assertSessionHasNoErrors();

        $rdv = RendezVous::where('demande_id', $demande->id)->sole();
        $this->assertSame(ModeConsultation::Domicile, $rdv->mode);
        $this->assertSame(['25.00', 'USD', '5.00', 'Gombe'], [(string) $rdv->prix, $rdv->devise, (string) $rdv->frais_deplacement, $rdv->domicile_commune]);
        $this->assertSame([self::ADRESSE, self::REPERE], [$rdv->domicile_adresse, $rdv->domicile_repere]);
        $this->assertSame(StatutRendezVous::EnAttentePaiement, $rdv->statut);

        // Chiffrée en base : une copie de la base ne livre pas les adresses des patients.
        $brut = DB::table('rendez_vous')->where('id', $rdv->id)->first(['domicile_adresse', 'domicile_repere']);
        $this->assertStringNotContainsString('Justice', (string) $brut->domicile_adresse);
        $this->assertStringNotContainsString('Portail', (string) $brut->domicile_repere);
    }

    public function test_le_repere_est_facultatif_l_adresse_et_la_commune_obligatoires(): void
    {
        $this->reserver($this->demande($this->patientDom), surcharge: ['repere' => ''])->assertSessionHasNoErrors();
        $this->assertNull(RendezVous::sole()->domicile_repere);

        $demande = $this->demande($this->patientDom);
        RendezVous::query()->update(['statut' => StatutRendezVous::Expire->value]);
        $this->reserver($demande, surcharge: ['adresse' => ''])->assertSessionHasErrors('adresse');
        $this->reserver($demande, surcharge: ['adresse' => 'chez moi'])->assertSessionHasErrors('adresse');
        $this->reserver($demande, surcharge: ['adresse' => str_repeat('a', 501)])->assertSessionHasErrors('adresse');
        $this->reserver($demande, surcharge: ['commune' => ''])->assertSessionHasErrors('commune');
        $this->assertSame(1, RendezVous::count(), 'Aucune visite sans adresse ni commune.');
    }

    public function test_seules_les_communes_ouvertes_avec_des_frais_sont_desservies(): void
    {
        $this->zone('Lemba', '6.00', active: false);
        $demande = $this->demande($this->patientDom);

        $this->reserver($demande, surcharge: ['commune' => 'Lemba'])->assertSessionHasErrors(['commune' => 'Pas encore de visite à domicile dans cette commune.']);
        $this->reserver($demande, surcharge: ['commune' => 'Kinshasa-Ville-Imaginaire'])->assertSessionHasErrors('commune');
        $this->reserver($demande, surcharge: ['commune' => 'Ngaliema'])->assertSessionHasErrors('commune');
        $this->assertSame(0, RendezVous::count());
    }

    public function test_pas_de_visite_chez_un_medecin_qui_ne_se_deplace_pas(): void
    {
        $this->seDeplace($this->medecinDom, false);

        $this->reserver($this->demande($this->patientDom))->assertSessionHasErrors(['creneau' => 'Ce médecin ne fait pas de visites à domicile.']);
        $this->assertSame(0, RendezVous::count());
        $this->assertSame([], $this->creneauxDomicile());
    }

    public function test_les_frais_doivent_etre_dans_la_devise_de_la_consultation(): void
    {
        $this->zone('Gombe', '15000', 'CDF');

        $this->reserver($this->demande($this->patientDom))
            ->assertSessionHasErrors(['creneau' => 'Les frais de déplacement de cette commune ne sont pas fixés dans la devise de la consultation.']);
        $this->assertSame(0, RendezVous::count());
    }

    public function test_le_service_refuse_une_visite_sans_adresse(): void
    {
        $this->expectException(ReservationRefusee::class);
        app(ReservationService::class)->reserver($this->demande($this->patientDom), $this->medecinDom, $this->type, $this->lundi('10:00'), ModeConsultation::Domicile);
    }

    public function test_les_autres_modes_n_ont_ni_adresse_ni_frais(): void
    {
        $this->reserver($demande = $this->demande($this->patientDom), surcharge: ['mode' => 'video'])->assertSessionHasNoErrors();

        $rdv = RendezVous::where('demande_id', $demande->id)->sole();
        $this->assertSame(ModeConsultation::Video, $rdv->mode);
        $this->assertSame(['20.00', null, null, null], [(string) $rdv->prix, $rdv->frais_deplacement, $rdv->domicile_commune, $rdv->domicile_adresse]);
    }

    // --- Temps de trajet -------------------------------------------------------------------------------

    public function test_le_temps_de_trajet_est_garde_libre_autour_d_une_visite(): void
    {
        // Consultation vidéo de 09:00 à 09:20 : une visite ne commence pas avant 09:50 (trajet de 30 minutes).
        $this->rendezVousExistant($this->medecinDom, $this->patient(), $this->lundi('09:00'), type: $this->type);

        $this->assertSame(['2026-12-07 10:00', '2026-12-07 10:20', '2026-12-07 10:40', '2026-12-07 11:00', '2026-12-07 11:20', '2026-12-07 11:40'],
            $this->creneauxDomicile());
        $this->assertContains('2026-12-07 09:20', $this->heures(app(CreneauxService::class)->creneaux($this->medecinDom, $this->type)),
            'Entre deux consultations sans déplacement, pas de trajet.');

        // Une visite à 10:20–10:40 : les consultations vidéo gardent aussi 30 minutes de part et d'autre.
        $visite = $this->enVisiteADomicile($this->rendezVousExistant($this->medecinDom, $this->patient(), $this->lundi('10:20'), type: $this->type));
        $this->assertSame(['2026-12-07 09:20', '2026-12-07 11:20', '2026-12-07 11:40'],
            $this->duLundi(app(CreneauxService::class)->creneaux($this->medecinDom, $this->type)));
        // Deux visites : un seul trajet entre elles.
        $this->assertSame(['2026-12-07 11:20', '2026-12-07 11:40'], $this->creneauxDomicile());

        $this->reserver($this->demande($this->patientDom), '09:40', ['mode' => 'video'])
            ->assertSessionHasErrors(['creneau' => 'Ce créneau n\'est plus disponible. Choisissez-en un autre.']);
        $this->assertSame(2, RendezVous::count());
        $this->assertSame(ModeConsultation::Domicile, $visite->mode);
    }

    public function test_le_trajet_suit_la_configuration(): void
    {
        config(['doc-and-i.domicile.trajet_minutes' => 0]);
        $this->rendezVousExistant($this->medecinDom, $this->patient(), $this->lundi('09:00'), type: $this->type);

        $this->assertContains('2026-12-07 09:20', $this->creneauxDomicile());
    }

    // --- Écrans ----------------------------------------------------------------------------------------

    public function test_la_page_des_creneaux_propose_le_domicile_avec_les_frais_de_chaque_commune(): void
    {
        $this->zone('Lemba', '7.50');
        $this->zone('Limete', '3000', 'CDF');
        $this->zone('Kintambo', '4.00', active: false);
        $this->rendezVousExistant($this->medecinDom, $this->patient(), $this->lundi('09:00'), type: $this->type);

        $this->actingAs($this->patientDom)
            ->get(route('rdv.demande.creneaux', [$this->demande($this->patientDom), 'type' => $this->type->id, 'medecin' => $this->medecinDom->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('RendezVous/Creneaux')
                // Communes ouvertes, dans la devise de la consultation, par ordre alphabétique.
                ->where('domicile.zones', [
                    ['commune' => 'Gombe', 'frais' => '5,00 USD', 'total' => '25,00 USD'],
                    ['commune' => 'Lemba', 'frais' => '7,50 USD', 'total' => '27,50 USD'],
                ])
                ->where('domicile.trajetMinutes', 30)
                ->where('joursDomicile.0.creneaux.0.heure', '10:00')
                ->where('jours.0.creneaux.0.heure', '09:20'));
    }

    public function test_pas_d_offre_a_domicile_sans_medecin_qui_se_deplace_ou_sans_commune_ouverte(): void
    {
        $voir = fn () => $this->actingAs($this->patientDom)
            ->get(route('rdv.demande.creneaux', [$this->demande($this->patientDom), 'type' => $this->type->id, 'medecin' => $this->medecinDom->id]));

        $this->zone('Gombe', '5.00', active: false);
        $voir()->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('domicile', null)->where('joursDomicile', []));

        $this->zone('Gombe', '5.00');
        $this->seDeplace($this->medecinDom, false);
        $voir()->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('domicile', null)->where('joursDomicile', []));
    }

    public function test_premier_medecin_disponible_a_domicile_parmi_ceux_qui_se_deplacent(): void
    {
        $sedentaire = $this->medecin([[1, '13:00', '14:00']], $this->medecinDom->specialite);
        $demande = $this->demande($this->patientDom);

        $this->actingAs($this->patientDom)
            ->get(route('rdv.demande.creneaux', [$demande, 'type' => $this->type->id, 'medecin' => 'premier']))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($sedentaire) {
                $page->where('jours.0.creneaux.0.heure', '09:00');
                $medecins = collect($page->toArray()['props']['joursDomicile'])->flatMap(fn ($j) => array_column($j['creneaux'], 'medecin_id'))->unique()->values()->all();
                $this->assertSame([$this->medecinDom->id], $medecins, 'Le médecin qui ne se déplace pas n\'est pas proposé à domicile.');
                $tous = collect($page->toArray()['props']['jours'])->flatMap(fn ($j) => array_column($j['creneaux'], 'medecin_id'))->unique()->values()->all();
                $this->assertContains($sedentaire->id, $tous);
            });
    }

    public function test_le_patient_retrouve_son_adresse_et_le_detail_du_prix(): void
    {
        $this->reserver($this->demande($this->patientDom))->assertSessionHasNoErrors();
        $rdv = RendezVous::sole();

        $this->actingAs($this->patientDom)->get(route('rdv.voir', $rdv))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('rendezVous.mode', 'domicile')
                ->where('rendezVous.mode_libelle', 'À domicile')
                ->where('rendezVous.prix', '25,00 USD')
                ->where('domicile', ['commune' => 'Gombe', 'adresse' => self::ADRESSE, 'repere' => self::REPERE, 'frais' => '5,00 USD']));

        // La liste « Mes rendez-vous » ne répète pas l'adresse.
        $this->actingAs($this->patientDom)->get(route('rdv.index'))->assertOk()->assertDontSee('Justice');
    }

    public function test_seul_le_medecin_du_rendez_vous_confirme_voit_l_adresse_dans_son_agenda(): void
    {
        $medecin = Medecin::whereKey($this->medecinDom->id)->firstOrFail();
        $this->activer($medecin->user);
        $confirme = $this->enVisiteADomicile($this->rendezVousExistant($medecin, $this->patientDom, $this->lundi('10:00'), type: $this->type));
        $enAttente = $this->enVisiteADomicile($this->rendezVousExistant($medecin, $this->patient(), $this->lundi('11:00'), statut: StatutRendezVous::EnAttentePaiement, type: $this->type));

        $this->commePersonnel($medecin->user)->get(route('personnel.medecin.agenda'))->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($confirme, $enAttente) {
                $rdv = collect($page->toArray()['props']['rendezVous'])->keyBy('id');
                $this->assertSame(['commune' => 'Gombe', 'adresse' => self::ADRESSE, 'repere' => self::REPERE, 'telephone' => $this->patientDom->telephone],
                    $rdv[$confirme->id]['domicile']);
                $this->assertSame('À domicile', $rdv[$confirme->id]['mode']);
                $this->assertNull($rdv[$enAttente->id]['domicile'], 'Créneau bloqué le temps du paiement : pas encore de relation de soin.');
            });

        $autre = $this->medecinActive();
        $this->commePersonnel($autre->user)->get(route('personnel.medecin.agenda'))->assertOk()->assertDontSee('Justice');
    }

    // --- Report, facture, rappel -----------------------------------------------------------------------

    public function test_un_report_garde_l_adresse_et_les_frais_et_respecte_le_trajet(): void
    {
        $visite = $this->enVisiteADomicile($this->rendezVousExistant($this->medecinDom, $this->patientDom, $this->lundi('10:00'), type: $this->type));
        $this->rendezVousExistant($this->medecinDom, $this->patient(), $this->lundi('11:00'), type: $this->type);
        $service = app(ReservationService::class);

        try {
            $service->reporter($visite, $this->lundi('11:40'));
            $this->fail('Le trajet après la consultation de 11:00 n\'est pas respecté.');
        } catch (ReservationRefusee) {
        }

        $service->reporter($visite, $this->lundi('09:00'));
        $visite = $visite->fresh();
        $this->assertTrue($visite->debut->equalTo($this->lundi('09:00')));
        $this->assertSame(['25.00', '5.00', 'Gombe', self::ADRESSE], [(string) $visite->prix, (string) $visite->frais_deplacement, $visite->domicile_commune, $visite->domicile_adresse]);

        // L'écran de report ne propose que des heures compatibles avec le trajet.
        $this->actingAs($this->patientDom)->get(route('rdv.report', $visite))->assertOk()
            ->assertInertia(function (AssertableInertia $page) {
                $lundi = $page->toArray()['props']['jours'][0];
                $this->assertSame('2026-12-07', $lundi['date']);
                $heures = array_column($lundi['creneaux'], 'heure');
                $this->assertNotContains('10:20', $heures, 'Moins de 30 minutes avant la consultation de 11:00.');
                $this->assertContains('09:20', $heures);
            });
    }

    public function test_la_facture_detaille_les_frais_de_deplacement(): void
    {
        $rdv = $this->enVisiteADomicile($this->rendezVousExistant($this->medecinDom, $this->patientDom, $this->lundi('10:00'), type: $this->type));
        $paiement = $this->paiementExistant($rdv, montant: '25.00');

        $facture = app(FacturationService::class)->emettreFacture($paiement);

        $this->assertStringStartsWith('Consultation à domicile du ', $facture->libelle);
        $this->assertStringContainsString($this->type->nom, $facture->libelle);
        $this->assertStringContainsString('dont déplacement (Gombe) : 5,00 USD', $facture->libelle);
        $this->assertStringNotContainsString('Justice', $facture->libelle, 'L\'adresse n\'est pas recopiée sur la facture.');
        $this->assertSame('25.00', (string) $facture->montant);
    }

    public function test_le_rappel_annonce_la_venue_du_medecin_sans_l_adresse(): void
    {
        $sms = new EnvoyeurSmsFactice;
        $this->app->instance(EnvoyeurSms::class, $sms);
        $this->enVisiteADomicile($this->rendezVousExistant($this->medecinDom, $this->patientDom, $this->lundi('09:00'), type: $this->type));
        $this->travelTo($this->lundi('08:05'));

        app(RappelsService::class)->envoyer();

        $this->assertSame('MEDIHOME : rappel, votre consultation commence a 09:00. Le medecin viendra chez vous : gardez votre telephone allume.', $sms->envoyes[0]['message'] ?? null);
    }

    public function test_la_base_refuse_une_visite_sans_adresse_ou_un_autre_mode_avec_une_adresse(): void
    {
        $rdv = $this->rendezVousExistant($this->medecinDom, $this->patientDom, $this->lundi('10:00'), type: $this->type);

        foreach ([
            fn () => DB::table('rendez_vous')->where('id', $rdv->id)->update(['mode' => 'domicile']),
            fn () => DB::table('rendez_vous')->where('id', $rdv->id)->update(['domicile_commune' => 'Gombe']),
        ] as $ecriture) {
            try {
                DB::transaction($ecriture);
                $this->fail('La contrainte de la base aurait dû refuser cette écriture.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('rendez_vous_domicile', $e->getMessage());
            }
        }
    }

    public function test_une_visite_se_construit_avec_une_adresse_propre(): void
    {
        $visite = VisiteDomicile::depuis(['commune' => ' Gombe ', 'adresse' => "  Avenue de la Justice 12,\r\n quartier Socimat ", 'repere' => '   ']);

        $this->assertSame(['Gombe', "Avenue de la Justice 12,\n quartier Socimat", null], [$visite->commune, $visite->adresse, $visite->repere]);
    }
}
