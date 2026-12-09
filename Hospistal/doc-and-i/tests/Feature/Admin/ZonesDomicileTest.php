<?php

namespace Tests\Feature\Admin;

use App\Models\EntreeJournalAdministration;
use App\Models\Medecin;
use App\Models\RendezVous;
use App\Models\User;
use App\Models\ZoneDomicile;
use Database\Seeders\ReferentielMedicalSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Support\ParcoursDomicile;
use Tests\Support\ParcoursRendezVous;
use Tests\Support\PersonnelDeTest;
use Tests\TestCase;

/**
 * Visites à domicile, côté administration (ADM-01) : les 24 communes de
 * Kinshasa, fermées et sans frais tant que le client n'a pas décidé ;
 * l'administrateur fixe les frais de déplacement et ouvre une commune, et
 * autorise un médecin à se déplacer. Tout va au journal d'administration.
 * Un changement de frais ne touche pas les visites déjà réservées (RG-13).
 */
class ZonesDomicileTest extends TestCase
{
    use ParcoursDomicile, ParcoursRendezVous, PersonnelDeTest, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolesSeeder::class, ReferentielMedicalSeeder::class]);
        $this->voyagerAuLundi('07:00');
        $this->admin = $this->personnelActive('admin_fonctionnel');
    }

    private function modifier(string $commune, array $donnees, ?User $qui = null): TestResponse
    {
        $zone = ZoneDomicile::where('commune', $commune)->firstOrFail();

        return $this->commePersonnel($qui ?? $this->admin)->from(route('personnel.admin.zones-domicile'))
            ->put(route('personnel.admin.zones-domicile.modifier', $zone), $donnees + ['frais' => '', 'devise' => 'USD', 'active' => false]);
    }

    public function test_les_24_communes_de_kinshasa_sont_fermees_et_sans_frais_au_depart(): void
    {
        $this->commePersonnel($this->admin)->get(route('personnel.admin.zones-domicile'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Personnel/Admin/ZonesDomicile')
                ->has('zones', 24)
                ->where('zones.0', ['id' => ZoneDomicile::where('commune', 'Bandalungwa')->value('id'), 'commune' => 'Bandalungwa',
                    'frais' => null, 'frais_affiche' => null, 'devise' => 'USD', 'active' => false])
                ->where('trajetMinutes', (int) config('doc-and-i.domicile.trajet_minutes'))
                ->where('retardMinutes', (int) config('doc-and-i.domicile.retard_absence_minutes')));

        $this->assertSame(0, ZoneDomicile::where('active', true)->count());
        $this->assertSame(['Gombe', 'Kinshasa', 'Maluku', 'Mont-Ngafula', 'Ndjili', 'Nsele'],
            ZoneDomicile::whereIn('commune', ['Gombe', 'Kinshasa', 'Maluku', 'Mont-Ngafula', 'Ndjili', 'Nsele'])->orderBy('commune')->pluck('commune')->all());
    }

    public function test_l_administrateur_fixe_les_frais_et_ouvre_une_commune_au_journal(): void
    {
        $this->modifier('Gombe', ['frais' => '5', 'devise' => 'USD', 'active' => true])
            ->assertSessionHasNoErrors()->assertSessionHas('succes', 'Gombe : visites à domicile ouvertes, frais de déplacement 5,00 USD.');

        $zone = ZoneDomicile::where('commune', 'Gombe')->sole();
        $this->assertSame(['5.00', 'USD', true], [(string) $zone->frais, $zone->devise, $zone->active]);
        $this->assertEquals([
            'commune' => 'Gombe', 'ancien_frais' => null, 'nouveau_frais' => '5.00', 'ancienne_devise' => 'USD', 'nouvelle_devise' => 'USD',
            'ancien_actif' => false, 'actif' => true,
        ], EntreeJournalAdministration::where('action', 'zone_domicile.modifier')->sole()->details);

        // Second envoi identique : rien ne change, rien au journal.
        $this->modifier('Gombe', ['frais' => '5.00', 'devise' => 'USD', 'active' => true])->assertSessionHas('succes', 'Aucun changement.');
        $this->assertSame(1, EntreeJournalAdministration::where('action', 'zone_domicile.modifier')->count());

        // Fermer garde les frais pour une réouverture.
        $this->modifier('Gombe', ['frais' => '5.00', 'devise' => 'USD', 'active' => false])
            ->assertSessionHas('succes', 'Gombe : plus de nouvelle visite à domicile. Les visites déjà réservées sont maintenues.');
        $this->assertSame(['5.00', false], [(string) $zone->fresh()->frais, $zone->fresh()->active]);
    }

    public function test_frais_valides_et_obligatoires_pour_ouvrir(): void
    {
        $this->modifier('Gombe', ['frais' => '', 'active' => true])->assertSessionHasErrors(['frais' => 'Fixez les frais de déplacement avant d\'ouvrir la commune.']);
        $this->modifier('Gombe', ['frais' => 'cinq', 'active' => true])->assertSessionHasErrors('frais');
        $this->modifier('Gombe', ['frais' => '-2', 'active' => true])->assertSessionHasErrors('frais');
        $this->modifier('Gombe', ['frais' => '1500,50', 'devise' => 'CDF', 'active' => true])->assertSessionHasErrors(['frais' => 'Le franc congolais se compte sans centimes.']);
        $this->modifier('Gombe', ['frais' => '5', 'devise' => 'EUR', 'active' => true])->assertSessionHasErrors('devise');
        $this->assertSame(0, ZoneDomicile::where('active', true)->count());
        $this->assertSame(0, EntreeJournalAdministration::where('action', 'zone_domicile.modifier')->count());

        // Zéro : déplacement offert, c'est une décision possible.
        $this->modifier('Gombe', ['frais' => '0', 'devise' => 'USD', 'active' => true])->assertSessionHasNoErrors()
            ->assertSessionHas('succes', 'Gombe : visites à domicile ouvertes, déplacement offert.');
        $this->modifier('Lemba', ['frais' => '15 000', 'devise' => 'CDF', 'active' => true])->assertSessionHasNoErrors();
        $this->assertSame('15000.00', (string) ZoneDomicile::where('commune', 'Lemba')->value('frais'));
    }

    public function test_la_base_refuse_une_commune_ouverte_sans_frais(): void
    {
        try {
            DB::transaction(fn () => DB::table('zones_domicile')->where('commune', 'Gombe')->update(['active' => true]));
            $this->fail('La contrainte de la base aurait dû refuser une commune ouverte sans frais.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('zones_domicile_ouverte_avec_frais', $e->getMessage());
        }
    }

    public function test_un_changement_de_frais_ne_touche_pas_les_visites_deja_reservees(): void
    {
        $this->zone('Gombe', '5.00');
        $medecin = $this->seDeplace($this->medecin([[1, '09:00', '12:00']]));
        $visite = $this->enVisiteADomicile($this->rendezVousExistant($medecin, $this->patient(), $this->lundi('10:00')));

        $this->modifier('Gombe', ['frais' => '8', 'devise' => 'USD', 'active' => true])->assertSessionHasNoErrors();

        $this->assertSame(['15.00', '5.00'], [(string) RendezVous::find($visite->id)->prix, (string) RendezVous::find($visite->id)->frais_deplacement]);
    }

    public function test_seul_l_administrateur_fonctionnel_gere_les_communes(): void
    {
        foreach (['caisse', 'support', 'auditeur'] as $role) {
            $agent = $this->personnelActive($role);
            $this->commePersonnel($agent)->get(route('personnel.admin.zones-domicile'))->assertForbidden();
            $this->modifier('Gombe', ['frais' => '5', 'active' => true], $agent)->assertForbidden();
        }
        $medecin = $this->medecinActive();
        $this->commePersonnel($medecin->user)->get(route('personnel.admin.zones-domicile'))->assertForbidden();
        $this->actingAs($this->patient())->get(route('personnel.admin.zones-domicile'))->assertForbidden();

        $this->assertSame(0, ZoneDomicile::where('active', true)->count());
    }

    // --- Médecins qui se déplacent -------------------------------------------------------------------------

    public function test_l_administrateur_autorise_un_medecin_a_se_deplacer(): void
    {
        $medecin = $this->medecinActive();
        $route = route('personnel.admin.personnel.medecin', $medecin->user_id);

        $this->commePersonnel($this->admin)->get(route('personnel.admin.personnel.fiche', $medecin->user_id))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('medecin.visitesDomicile', false));

        $this->commePersonnel($this->admin)->put($route, ['specialite' => 'medecine-generale', 'visites_domicile' => true])->assertSessionHasNoErrors();
        $this->assertTrue(Medecin::find($medecin->id)->visites_domicile);
        $this->assertEquals(['specialite_avant' => 'medecine-generale', 'specialite' => 'medecine-generale', 'presentation_modifiee' => false,
            'visites_domicile_avant' => false, 'visites_domicile' => true],
            EntreeJournalAdministration::where('action', 'medecin.profil_modifie')->sole()->details);

        // Le formulaire sans la case ne change pas le choix déjà fait.
        $this->commePersonnel($this->admin)->put($route, ['specialite' => 'medecine-generale'])->assertSessionHasNoErrors();
        $this->assertTrue(Medecin::find($medecin->id)->visites_domicile);

        $this->commePersonnel($this->admin)->put($route, ['specialite' => 'medecine-generale', 'visites_domicile' => 'peut-etre'])->assertSessionHasErrors('visites_domicile');
        $this->commePersonnel($this->personnelActive('caisse'))->put($route, ['specialite' => 'medecine-generale', 'visites_domicile' => false])->assertForbidden();
        $this->assertTrue(Medecin::find($medecin->id)->visites_domicile);
    }
}
