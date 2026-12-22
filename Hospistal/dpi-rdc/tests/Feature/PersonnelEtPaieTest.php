<?php

namespace Tests\Feature;

use App\Models\AbsenceAgent;
use App\Models\Agent;
use App\Models\AvanceSalaire;
use App\Models\BulletinPaie;
use App\Models\CategorieAgent;
use App\Models\CompteTresorerie;
use App\Models\Depense;
use App\Models\Establishment;
use App\Models\PeriodePaie;
use App\Models\RubriquePaie;
use App\Models\User;
use App\Services\ComptabiliteService;
use App\Services\PaieService;
use App\Services\PersonnelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Le personnel et la paie : la fiche d'un agent, ses congés, le salaire de
 * sa catégorie, son bulletin, et ce que la trésorerie doit sortir pour lui.
 */
class PersonnelEtPaieTest extends TestCase
{
    use RefreshDatabase;

    protected User $rh;

    protected User $directeur;

    protected Establishment $etab;

    protected CategorieAgent $infirmiers;

    protected CategorieAgent $medecins;

    protected function setUp(): void
    {
        parent::setUp();
        // Octobre 2026 : 27 jours ouvrables, du lundi au samedi.
        $this->travelTo(Carbon::parse('2026-10-28 12:00:00'));
        $this->seed();
        $this->etab = Establishment::firstOrFail();
        $this->rh = $this->compte('gestionnaire_rh');
        $this->directeur = $this->compte('directeur');
        CompteTresorerie::whereIn('type', ['caisse', 'banque'])->update(['solde_initial' => 50000000]);

        $this->infirmiers = CategorieAgent::where('code', 'INF-A2')->firstOrFail();
        $this->medecins = CategorieAgent::where('code', 'MED-GEN')->firstOrFail();
        $this->actingAs($this->rh);
        $this->put(route('personnel.categories.update', $this->infirmiers), [
            'code' => 'INF-A2', 'libelle' => 'Infirmiers diplômés (A2)', 'salaire_base' => 500000, 'devise' => 'CDF',
            'bareme' => [
                $this->rubrique('PRISQ') => ['valeur' => 10], $this->rubrique('LOGT') => ['valeur' => 60000, 'devise' => 'CDF'],
                $this->rubrique('GARDE') => ['valeur' => 10000, 'devise' => 'CDF'], $this->rubrique('ALLOC') => ['valeur' => ''],
            ],
        ])->assertSessionHas('success');
        $this->medecins->update(['salaire_base' => 3000000]);
    }

    protected function compte(string $role): User
    {
        $u = User::factory()->create(['establishment_id' => $this->etab->id]);
        $u->assignRole($role);

        return $u;
    }

    protected function rubrique(string $code): string
    {
        return RubriquePaie::where('code', $code)->value('id');
    }

    protected function agent(CategorieAgent $categorie, string $nom, array $de = []): Agent
    {
        return Agent::create($de + [
            'establishment_id' => $this->etab->id, 'matricule' => 'M-'.$nom, 'nom' => $nom, 'prenom' => 'Test', 'categorie_agent_id' => $categorie->id,
            'date_embauche' => '2020-01-01', 'regime' => 'contractuel', 'statut' => 'actif', 'mode_paiement' => 'especes', 'numero_cnss' => 'C-'.$nom,
        ]);
    }

    protected function confirmerTaux(): void
    {
        app(PaieService::class)->regler(PaieService::PARAMETRES, true);
    }

    protected function preparer(string $mois = '2026-10'): PeriodePaie
    {
        $this->actingAs($this->rh)->post(route('paie.preparer'), ['mois' => $mois])->assertSessionHas('success');

        return PeriodePaie::where('mois', $mois)->firstOrFail();
    }

    // ── Bulletin ─────────────────────────────────────────────────────────

    public function test_le_bulletin_suit_la_categorie_les_gardes_et_les_retenues(): void
    {
        $a = $this->agent($this->infirmiers, 'KASONGO', ['personnes_a_charge' => 3, 'enfants_a_charge' => 2]);
        $p = $this->preparer();
        $this->post(route('paie.variables.store', $p), ['agent_id' => $a->id, 'rubrique_paie_id' => $this->rubrique('GARDE'), 'quantite' => 4, 'devise' => 'CDF'])->assertSessionHas('success');

        $b = BulletinPaie::firstOrFail();
        // 500 000 + 10 % de risque + 4 gardes à 10 000 = 590 000 cotisables ; 60 000 de logement.
        $this->assertEquals(650000, $b->brut);
        $this->assertEquals(29500, $b->cnss_agent);
        // (1 944 000 × 3 % + 4 782 000 × 15 %) / 12, moins 6 % pour trois personnes.
        $this->assertEquals(60757, $b->ipr);
        $this->assertEquals(559743, $b->net);
        $this->assertEquals([76700, 17700, 1180], [(float) $b->cnss_patronale, (float) $b->inpp, (float) $b->onem]);
        $this->assertNull($b->anomalie);

        $this->get(route('paie.bulletin', $b))->assertOk()->assertSee('KASONGO')->assertSee('Gardes')->assertSee("559\u{00A0}743");
        $this->delete(route('paie.variables.destroy', [$p, \App\Models\VariablePaie::firstOrFail()]))->assertSessionHas('success');
        $this->assertEquals(610000, BulletinPaie::firstOrFail()->brut);
    }

    public function test_absences_embauche_en_cours_de_mois_et_salaire_propre(): void
    {
        $absent = $this->agent($this->medecins, 'ABSENT');
        $this->post(route('personnel.absences.store'), ['agent_id' => $absent->id, 'type' => 'sans_solde', 'du' => '2026-10-26', 'au' => '2026-10-31'])->assertSessionHas('success');
        $this->post(route('personnel.absences.store'), ['agent_id' => $absent->id, 'type' => 'annuel', 'du' => '2026-10-30', 'au' => '2026-11-03'])->assertSessionHas('error');
        $this->agent($this->medecins, 'NOUVEAU', ['date_embauche' => '2026-10-19']);
        $this->agent($this->medecins, 'NEGOCIE', ['salaire_base' => 1000, 'devise_salaire' => 'USD']);
        $etat = $this->agent($this->medecins, 'ETAT', ['regime' => 'etat', 'soumis_cnss' => false, 'soumis_ipr' => false]);
        $this->post(route('personnel.elements.store', $etat), ['rubrique_paie_id' => $this->rubrique('PRIME'), 'valeur' => 150000, 'devise' => 'CDF'])->assertSessionHas('success');
        $this->agent($this->medecins, 'PARTI', ['statut' => 'sorti', 'date_sortie' => '2026-09-15']);
        $this->agent($this->medecins, 'SUSPENDU', ['statut' => 'suspendu']);

        $this->preparer();
        $de = fn (string $nom) => BulletinPaie::whereHas('agent', fn ($q) => $q->where('nom', $nom))->first();
        $this->assertSame(4, BulletinPaie::count());
        // Le mois se paie sur 26 jours. Six jours sans solde ; embauché le 19, douze jours faits.
        $this->assertEquals([20, round(3000000 * 20 / 26)], [$de('ABSENT')->jours_payes, (float) $de('ABSENT')->brut]);
        $this->assertEquals([12, round(3000000 * 12 / 26)], [$de('NOUVEAU')->jours_payes, (float) $de('NOUVEAU')->brut]);
        $this->assertEqualsWithDelta(1000 * app(\App\Services\DeviseService::class)->taux('USD'), (float) $de('NEGOCIE')->brut, 1);
        // L'État paie son salaire ; l'hôpital, seulement sa prime.
        $this->assertEquals([150000, 150000], [(float) $de('ETAT')->brut, (float) $de('ETAT')->net]);
    }

    // ── Circuit ──────────────────────────────────────────────────────────

    public function test_une_paie_se_prepare_se_valide_et_se_paie_par_categorie(): void
    {
        $this->agent($this->infirmiers, 'ILUNGA');
        $this->agent($this->infirmiers, 'BANZA');
        $medecin = $this->agent($this->medecins, 'MUTOMBO', ['mode_paiement' => 'virement', 'banque' => 'Rawbank', 'numero_compte' => '00012-34']);
        $this->post(route('personnel.elements.store', $medecin), ['rubrique_paie_id' => $this->rubrique('MUTU'), 'valeur' => 25000, 'devise' => 'CDF']);
        $p = $this->preparer();
        $this->post(route('paie.preparer'), ['mois' => '2026-10'])->assertSessionHas('error');
        $this->post(route('paie.preparer'), ['mois' => '2026-11'])->assertSessionHas('error');

        // Celui qui prépare ne valide pas ; et pas de validation sans taux confirmés.
        $this->post(route('paie.valider', $p))->assertForbidden();
        $this->actingAs($this->directeur)->post(route('paie.valider', $p))->assertSessionHas('error', fn ($m) => str_contains($m, 'confirmés'));
        $this->confirmerTaux();
        $this->post(route('paie.valider', $p))->assertSessionHas('success');

        $p->refresh();
        $parCategorie = app(PaieService::class)->parCategorie($p);
        $this->assertSame(['Médecins généralistes', 'Infirmiers diplômés (A2)'], $parCategorie->pluck('libelle')->all());
        $this->assertEqualsWithDelta((float) $p->total_net, $parCategorie->sum('net'), 0.01);

        // Une dépense approuvée par catégorie, les cotisations, la mutuelle : tout le coût de la paie.
        $this->assertSame(['cnss', 'inpp', 'ipr', 'onem', 'paie', 'paie', 'retenue'], $p->depenses()->pluck('origine')->sort()->values()->all());
        $this->assertEqualsWithDelta((float) $p->total_brut + (float) $p->total_charges_patronales, (float) $p->depenses()->sum('montant_cdf'), 0.01);
        $this->assertLivresJustes();

        // Validée, elle ne bouge plus.
        $this->actingAs($this->rh)->post(route('paie.recalculer', $p))->assertSessionHas('error');
        $depense = Depense::where('origine', 'paie')->where('categorie_agent_id', $this->medecins->id)->firstOrFail();
        $this->actingAs($this->directeur)->post(route('finance.depenses.rejeter', $depense), ['motif_rejet' => 'x'])->assertSessionHas('error');

        $banque = CompteTresorerie::where('type', 'banque')->firstOrFail();
        $this->post(route('finance.depenses.payer', $depense), ['compte_tresorerie_id' => $banque->id])->assertSessionHas('success');
        $this->assertNotNull($medecin->bulletins()->first()->paye_le);
        $this->assertSame('validee', $p->fresh()->statut);
        $this->assertLivresJustes();
        $this->post(route('paie.rouvrir', $p), ['motif' => 'Erreur'])->assertSessionHas('error');
        foreach ($p->depenses()->where('statut', 'approuvee')->get() as $d) {
            $this->post(route('finance.depenses.payer', $d), ['compte_tresorerie_id' => $banque->id])->assertSessionHas('success');
        }
        $this->assertSame('payee', $p->fresh()->statut);
        $this->assertLivresJustes();
        $c = app(ComptabiliteService::class);
        foreach (['4310', '4470', '4330', '4220'] as $compte) {
            $this->assertEquals(0, $c->soldeCompte($compte), $compte);
        }

        foreach ([['paie.index', []], ['paie.show', [$p]], ['paie.show', [$p, 'categorie' => $this->medecins->id]], ['paie.livre', [$p]], ['paie.bulletins', [$p]], ['paie.paiements', [$p, 'mode' => 'virement']], ['paie.paiements', [$p]], ['paie.declarations', [$p]], ['paie.reglages', []], ['paie.avances', []]] as [$r, $args]) {
            $this->get(route($r, $args))->assertOk();
        }
        $this->get(route('paie.paiements', [$p, 'mode' => 'virement']))->assertSee('00012-34')->assertDontSee('ILUNGA');
        foreach (['paie.livre', 'paie.declarations', 'paie.paiements'] as $r) {
            $this->assertStringContainsString('ILUNGA', $this->get(route($r, [$p, 'format' => 'csv']))->assertOk()->streamedContent());
        }
    }

    public function test_une_paie_rouverte_rejette_ses_depenses(): void
    {
        $this->agent($this->infirmiers, 'ILUNGA');
        $p = $this->preparer();
        $this->confirmerTaux();
        $this->actingAs($this->directeur)->post(route('paie.valider', $p))->assertSessionHas('success');
        $this->post(route('paie.rouvrir', $p), ['motif' => 'Garde oubliée'])->assertSessionHas('success');
        $this->assertSame('brouillon', $p->fresh()->statut);
        $this->assertSame(0, Depense::where('statut', 'approuvee')->count());
        $this->assertLivresJustes();

        $this->actingAs($this->rh)->post(route('paie.recalculer', $p))->assertSessionHas('success');
        $this->actingAs($this->directeur)->post(route('paie.valider', $p))->assertSessionHas('success');
        $this->assertLivresJustes();

        // Un taux modifié est un taux à confirmer de nouveau.
        app(PaieService::class)->regler(['inpp' => 3.5] + PaieService::PARAMETRES, false);
        $this->assertNull(app(PaieService::class)->confirmation());
    }

    public function test_une_avance_se_verse_puis_se_reprend_sur_les_salaires(): void
    {
        $compte = $this->compte('infirmier');
        $agent = $this->agent($this->infirmiers, 'BORROWER', ['user_id' => $compte->id]);
        $this->actingAs($compte)->post(route('compte.avances.store'), ['montant' => 100000, 'mensualites' => 2, 'motif' => 'Rentrée scolaire'])->assertSessionHas('success');
        $this->post(route('compte.avances.store'), ['montant' => 100000, 'mensualites' => 2, 'motif' => 'Encore'])->assertSessionHas('error');
        $avance = AvanceSalaire::firstOrFail();
        $this->post(route('paie.avances.decider', $avance), ['decision' => 'accorder'])->assertForbidden();
        $this->actingAs($this->directeur)->post(route('paie.avances.decider', $avance), ['decision' => 'accorder'])->assertSessionHas('success');
        $this->post(route('finance.depenses.payer', $avance->fresh()->depense), ['compte_tresorerie_id' => CompteTresorerie::where('type', 'caisse')->value('id')])->assertSessionHas('success');
        $this->assertSame('versee', $avance->fresh()->statut);
        $this->assertLivresJustes();
        $this->assertEquals(100000, app(ComptabiliteService::class)->soldeCompte('4210'));

        $this->confirmerTaux();
        foreach (['2026-10', '2026-11'] as $i => $mois) {
            $this->travelTo(Carbon::parse($mois.'-28 12:00:00'));
            $p = $this->preparer($mois);
            $this->assertEquals(50000, $p->bulletins()->first()->avances);
            $this->actingAs($this->directeur)->post(route('paie.valider', $p))->assertSessionHas('success');
            $this->assertSame($i === 0 ? 'versee' : 'soldee', $avance->fresh()->statut);
        }
        $this->assertLivresJustes();
        $this->assertEquals(0, app(ComptabiliteService::class)->soldeCompte('4210'));

        // Il ne voit que ses propres bulletins, une fois validés.
        $bulletin = $agent->bulletins()->first();
        $this->actingAs($compte)->get(route('compte.dossier'))->assertOk()->assertSee('Octobre 2026');
        $this->get(route('compte.bulletin', $bulletin))->assertOk();
        $this->actingAs($this->compte('infirmier'))->get(route('compte.bulletin', $bulletin))->assertForbidden();
        $this->get(route('compte.dossier'))->assertOk();
    }

    private function assertLivresJustes(): void
    {
        app(ComptabiliteService::class)->comptabiliser();
        foreach (app(ComptabiliteService::class)->controles() as $c) {
            $this->assertEqualsWithDelta(0, $c->ecart, 0.05, "{$c->libelle} : livres {$c->livres}, terrain {$c->terrain}");
        }
    }

    // ── Personnel ────────────────────────────────────────────────────────

    public function test_la_fiche_d_un_agent_ses_contrats_et_son_depart(): void
    {
        $this->get(route('personnel.create'))->assertOk();
        $this->post(route('personnel.store'), [
            'matricule' => 'AG-0100', 'nom' => 'Tshibola', 'prenom' => 'Anne', 'sexe' => 'F', 'categorie_agent_id' => $this->infirmiers->id, 'regime' => 'contractuel',
            'mode_paiement' => 'mobile_money', 'telephone_paiement' => '0810000000', 'date_embauche' => '2026-07-01', 'devise_salaire' => 'CDF', 'soumis_cnss' => 1, 'soumis_ipr' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $a = Agent::where('matricule', 'AG-0100')->firstOrFail();

        $this->post(route('personnel.contrats.store', $a), ['type' => 'cdd', 'date_debut' => '2026-07-01'])->assertSessionHasErrors('date_fin');
        $this->post(route('personnel.contrats.store', $a), ['type' => 'cdd', 'date_debut' => '2026-07-01', 'date_fin' => '2026-11-30'])->assertSessionHas('success');
        $this->assertCount(1, app(PersonnelService::class)->contratsAFinir());
        $this->get(route('personnel.index'))->assertOk()->assertSee('30/11/2026');
        // Embauchée en juillet : six mois sur douze.
        $this->assertSame(9, app(PersonnelService::class)->conges($a)->acquis);

        $this->get(route('personnel.show', $a))->assertOk()->assertSee('AG-0100');
        $this->get(route('personnel.edit', $a))->assertOk();
        $this->get(route('personnel.categories'))->assertOk()->assertSee("500\u{00A0}000 CDF");
        $this->get(route('personnel.absences'))->assertOk();
        $this->assertStringContainsString('AG-0100', $this->get(route('personnel.index', ['format' => 'csv']))->assertOk()->streamedContent());
        $this->post(route('personnel.sortie', $a), ['date_sortie' => '2026-10-28', 'motif_sortie' => 'Démission'])->assertSessionHasNoErrors();
        $this->assertSame('sorti', $a->fresh()->statut);
    }

    public function test_un_conge_se_demande_et_un_autre_le_decide(): void
    {
        $compte = $this->compte('infirmier');
        $agent = $this->agent($this->infirmiers, 'CONGE', ['user_id' => $compte->id]);
        $this->actingAs($compte)->post(route('compte.conges.store'), ['type' => 'annuel', 'du' => '2026-11-02', 'au' => '2026-11-07'])->assertSessionHas('success');
        $absence = AbsenceAgent::firstOrFail();
        $this->assertEquals(6, $absence->jours);
        $this->post(route('personnel.absences.decider', $absence), ['statut' => 'approuvee'])->assertForbidden();
        $this->actingAs($this->rh)->get(route('personnel.absences'))->assertOk()->assertSee('CONGE');
        $this->post(route('personnel.absences.decider', $absence), ['statut' => 'refusee'])->assertSessionHasErrors('reponse');
        $this->post(route('personnel.absences.decider', $absence), ['statut' => 'approuvee'])->assertSessionHas('success');
        $this->assertSame(12, app(PersonnelService::class)->conges($agent, 2026)->reste);
        $this->get(route('personnel.absences', ['mois' => '2026-11']))->assertOk()->assertSee('CONGE');
    }

    public function test_les_comptes_existants_deviennent_des_fiches(): void
    {
        $medecin = $this->compte('medecin');
        $attendu = app(PersonnelService::class)->comptesSansFiche()->count();
        $this->post(route('personnel.importer'))->assertSessionHas('success');
        $this->assertSame($attendu, Agent::count());
        $this->assertSame($this->medecins->id, Agent::where('user_id', $medecin->id)->firstOrFail()->categorie_agent_id);
        $this->assertCount(0, app(PersonnelService::class)->comptesSansFiche());
    }

    public function test_trois_cents_agents_se_paient_sans_requete_par_agent(): void
    {
        $lignes = [];
        for ($i = 0; $i < 300; $i++) {
            $lignes[] = ['id' => (string) \Illuminate\Support\Str::uuid(), 'establishment_id' => $this->etab->id, 'matricule' => 'V-'.$i, 'nom' => 'AGENT'.$i, 'prenom' => 'X',
                'categorie_agent_id' => $i % 2 ? $this->infirmiers->id : $this->medecins->id, 'date_embauche' => '2020-01-01', 'regime' => 'contractuel', 'statut' => 'actif',
                'mode_paiement' => 'especes', 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('agents')->insert($lignes);
        $p = $this->preparer();
        $this->assertSame(300, $p->effectif);

        foreach ([['paie.show', [$p]], ['paie.livre', [$p]], ['paie.bulletins', [$p]], ['paie.declarations', [$p]], ['personnel.index', []]] as [$route, $args]) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route($route, $args))->assertOk();
            $this->assertLessThan(45, count(DB::getQueryLog()), $route);
            DB::disableQueryLog();
        }
    }
}
