<?php

namespace Tests\Feature;

use App\Models\Assurance;
use App\Models\Avoir;
use App\Models\BudgetRecette;
use App\Models\Budget;
use App\Models\CompteTresorerie;
use App\Models\Ecriture;
use App\Models\EngagementPaiement;
use App\Models\Establishment;
use App\Models\Facture;
use App\Models\Fournisseur;
use App\Models\Immobilisation;
use App\Models\Medicament;
use App\Models\Officine;
use App\Models\Patient;
use App\Models\PatientAssurance;
use App\Models\ReceptionStock;
use App\Models\RejetConvention;
use App\Models\RubriqueDepense;
use App\Models\Service;
use App\Models\User;
use App\Models\Visit;
use App\Services\AcompteService;
use App\Services\AvoirService;
use App\Services\ComptabiliteService;
use App\Services\ConventionService;
use App\Services\CreanceService;
use App\Services\FacturationService;
use App\Services\FinanceService;
use App\Services\ProductionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * La comptabilité : ce qui est produit et par qui c'est dû, ce qui est échu,
 * le budget, et des livres qui disent la même chose que la caisse, le
 * recouvrement et le dépôt.
 */
class ComptabiliteTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Establishment $etab;

    protected Assurance $sonas;

    protected CompteTresorerie $caisse;

    protected function setUp(): void
    {
        parent::setUp();
        // Un 20 du mois à midi : les retards ne dépendent pas du jour du test.
        $this->travelTo(Carbon::parse('2026-10-20 12:00:00'));
        $this->seed();
        $this->admin = User::where('email', 'admin@dpi-rdc.local')->firstOrFail();
        $this->etab = Establishment::firstOrFail();
        $this->caisse = CompteTresorerie::where('type', 'caisse')->firstOrFail();
        $this->actingAs($this->admin);
        $this->sonas = Assurance::firstOrCreate(['code' => 'SONAS'], [
            'nom' => 'SONAS', 'taux_couverture' => 80, 'est_actif' => true,
            'delai_reglement_jours' => 30, 'mode_reglement' => 'virement', 'periodicite_facturation' => 'mensuelle',
        ]);
    }

    protected function agent(string $role): User
    {
        $u = User::factory()->create(['establishment_id' => $this->etab->id]);
        $u->assignRole($role);

        return $u;
    }

    protected function patient(bool $assure, string $prenom): Patient
    {
        $p = Patient::create([
            'establishment_id' => $this->etab->id, 'dossier_number' => 'PAT-C-'.$prenom, 'nom' => 'ILUNGA', 'prenom' => $prenom,
            'sexe' => 'F', 'date_naissance' => '1990-01-01', 'type_prise_en_charge' => $assure ? 'assurance' : 'prive',
        ]);
        if ($assure) {
            PatientAssurance::create([
                'patient_id' => $p->id, 'assurance_id' => $this->sonas->id, 'numero_police' => 'SN-'.$prenom,
                'date_debut' => now()->subYear()->toDateString(), 'annee_courante' => now()->year, 'est_actif' => true,
            ]);
        }

        return $p;
    }

    protected function visite(Patient $p): Visit
    {
        return Visit::create([
            'patient_id' => $p->id, 'establishment_id' => $this->etab->id, 'user_id' => $this->admin->id, 'type' => 'hospitalisation',
            'statut' => 'en_cours', 'date_entree' => now()->subDays(2), 'service_id' => Service::where('is_active', true)->value('id'), 'motif_consultation' => 'Paludisme',
        ]);
    }

    protected function facture(Patient $p, ?Visit $v = null): Facture
    {
        return app(FacturationService::class)->creerFactureHospitalisation($v ?? $this->visite($p))->fresh('lignes');
    }

    protected function payer(Facture $f, float $montant, string $mode = 'especes'): void
    {
        app(FacturationService::class)->validerPaiement($f->fresh(), $montant, 'CDF', $mode);
    }

    protected function assertLivresJustes(): void
    {
        app(ComptabiliteService::class)->comptabiliser();
        foreach (app(ComptabiliteService::class)->controles() as $c) {
            $this->assertEqualsWithDelta(0, $c->ecart, 0.05, "{$c->libelle} : livres {$c->livres}, terrain {$c->terrain}");
        }
    }

    // ── Production ───────────────────────────────────────────────────────

    public function test_la_production_separe_assurance_ticket_moderateur_et_patients_payants(): void
    {
        $assuree = $this->facture($this->patient(true, 'Assuree'));
        $payante = $this->facture($this->patient(false, 'Payante'));
        $this->assertGreaterThan(0, (float) $assuree->assurance_part);

        $t = app(ProductionService::class)->totaux('2026-10-01', '2026-10-31');
        $this->assertEqualsWithDelta((float) $assuree->assurance_part, $t['assurance'], 0.01);
        $this->assertEqualsWithDelta((float) $assuree->patient_part, $t['ticket'], 0.01);
        $this->assertEqualsWithDelta((float) $payante->total_ttc, $t['payant'], 0.01);

        foreach (array_keys(ProductionService::AXES) as $axe) {
            $l = app(ProductionService::class)->par($axe, '2026-10-01', '2026-10-31');
            $this->assertEqualsWithDelta($t['net'], $l->sum('net'), 0.05, $axe);
            $this->assertEqualsWithDelta($t['ticket'], $l->sum('ticket'), 0.05, $axe);
            $this->assertEqualsWithDelta($t['assurance'], $l->sum('assurance'), 0.05, $axe);
            $this->get(route('compta.production', ['axe' => $axe, 'du' => '2026-10-01', 'au' => '2026-10-31']))->assertOk()->assertSee('Ticket modérateur');
        }

        app(AvoirService::class)->emettre($payante, 'doublon', 'Émise deux fois.');
        $this->assertEqualsWithDelta((float) $assuree->total_ttc, app(ProductionService::class)->totaux('2026-10-01', '2026-10-31')['net'], 0.01);

        $csv = $this->get(route('compta.production', ['format' => 'csv', 'axe' => 'payeur', 'du' => '2026-10-01', 'au' => '2026-10-31']))->assertOk()->streamedContent();
        $this->assertStringContainsString('SONAS', $csv);
    }

    // ── Créances ─────────────────────────────────────────────────────────

    public function test_les_creances_vieillissent_par_debiteur(): void
    {
        $assuree = $this->facture($this->patient(true, 'Assuree'));
        $payante = $this->facture($this->patient(false, 'Payante'));
        $moitie = floor((float) $payante->total_ttc / 2);
        $this->payer($payante, $moitie);

        $s = app(CreanceService::class)->synthese()['lignes'];
        $this->assertEqualsWithDelta((float) $assuree->patient_part, $s['ticket']['total'], 0.01);
        $this->assertEqualsWithDelta((float) $payante->total_ttc - $moitie, $s['payant']['0_30'], 0.01);
        $this->assertEqualsWithDelta((float) $assuree->assurance_part, $s['a_facturer']['total'], 0.01);

        app(ConventionService::class)->emettre($this->sonas, '2026-10-01', '2026-10-31')->update(['date_depot' => '2026-10-20']);
        $this->travel(75)->days();

        $s = app(CreanceService::class)->synthese();
        $this->assertEqualsWithDelta((float) $assuree->patient_part, $s['lignes']['ticket']['61_90'], 0.01);
        $this->assertEqualsWithDelta((float) $assuree->assurance_part, $s['lignes']['assurance']['31_60'], 0.01);
        $this->assertEquals(0, $s['lignes']['a_facturer']['total']);
        $this->assertEqualsWithDelta($s['lignes']['ticket']['total'] * 0.5 + $s['lignes']['payant']['total'] * 0.5 + $s['lignes']['assurance']['total'] * 0.25, $s['total']['provision'], 0.05);

        $this->get(route('compta.creances'))->assertOk()->assertSee('SONAS')->assertSee('Risque de perte');
        $this->get(route('compta.creances.patients', ['nature' => 'ticket']))->assertOk()->assertSee('Assuree')->assertDontSee('Payante');
        $this->get(route('compta.creances.patients', ['recherche' => 'payante', 'tranche' => '61_90']))->assertOk()->assertSee('Payante')->assertDontSee('Assuree');
        $this->get(route('compta.creances.patient', $payante->patient_id))->assertOk()->assertSee($payante->numero_facture);
        $this->get(route('compta.creances.assurance', $this->sonas))->assertOk()->assertSee('échu');
        $this->get(route('compta.creances.assurance', [$this->sonas, 'imprimer' => 1]))->assertOk()->assertSee('Relevé de compte');

        // Trois mois de délai accordés : plus rien n'est échu côté patients.
        $this->post(route('compta.creances.regler'), ['delai' => 90, 'provisions' => ['non_echu' => 0, '0_30' => 10, '31_60' => 20, '61_90' => 60, 'plus_90' => 100]])->assertSessionHas('success');
        $s = app(CreanceService::class)->synthese()['lignes'];
        $this->assertEquals(0, $s['ticket']['echu']);
        $this->assertEqualsWithDelta($s['assurance']['total'] * 0.2, $s['assurance']['provision'], 0.05);
    }

    public function test_un_engagement_de_paiement_se_suit_tout_seul(): void
    {
        $patient = $this->patient(false, 'Endettee');
        $facture = $this->facture($patient);
        $du = (float) $facture->total_ttc;

        $this->post(route('compta.engagements.store', $patient), ['montant' => $du * 2, 'nombre' => 2, 'premiere' => '2026-11-05'])->assertSessionHas('error');
        $this->post(route('compta.engagements.store', $patient), ['montant' => $du, 'nombre' => 3, 'premiere' => '2026-11-05', 'garant_nom' => 'Papa Ilunga'])->assertSessionHas('success');
        $this->post(route('compta.engagements.store', $patient), ['montant' => $du, 'nombre' => 1, 'premiere' => '2026-11-05'])->assertSessionHas('error');

        $e = EngagementPaiement::firstOrFail();
        $this->assertEqualsWithDelta($du, array_sum(array_column($e->echeances, 'montant')), 0.01);
        $this->get(route('compta.engagements.imprimer', $e))->assertOk()->assertSee('Papa Ilunga');

        $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));
        $suivi = fn () => app(CreanceService::class)->suivre(collect([$e->fresh()]))->first();
        $this->assertEqualsWithDelta($e->echeances[0]['montant'], $suivi()->en_retard, 0.01);
        $this->payer($facture, (float) $e->echeances[0]['montant']);
        $this->assertEquals(0, $suivi()->en_retard);
        $this->assertSame('a_venir', $suivi()->suivi[1]->etat);
        $this->payer($facture, $du - (float) $e->echeances[0]['montant']);
        $this->assertEquals(0, $suivi()->reste);
    }

    // ── Livres ───────────────────────────────────────────────────────────

    public function test_les_livres_disent_la_meme_chose_que_le_terrain(): void
    {
        $this->caisse->update(['solde_initial' => 5000000, 'date_solde_initial' => '2026-10-01']);

        // Un patient payant paie en deux fois ; un autre reçoit un avoir après paiement.
        $f1 = $this->facture($this->patient(false, 'Un'));
        $this->payer($f1, 10000);
        $this->payer($f1, 5000, 'mobile_money');
        $f2 = $this->facture($this->patient(false, 'Deux'));
        $this->payer($f2, (float) $f2->total_ttc);
        $avoir = app(AvoirService::class)->emettre($f2->fresh(), 'erreur_tarif', 'Trop facturé.', [$f2->lignes->first()->id => 1]);
        $this->assertInstanceOf(Avoir::class, $avoir);

        // Un acompte imputé, puis le reste rendu.
        $v3 = $this->visite($this->patient(false, 'Trois'));
        app(AcompteService::class)->encaisser($v3, 500000, 'CDF', 'especes');
        $f3 = $this->facture($v3->patient, $v3);
        app(AcompteService::class)->imputer($f3, true);
        app(AcompteService::class)->rembourser($v3->fresh());

        // Deux assurées : l'une sur bordereau, réglé en partie et rejeté en partie ; l'autre pas encore facturée.
        $f4 = $this->facture($this->patient(true, 'Quatre'));
        $bordereau = app(ConventionService::class)->emettre($this->sonas, '2026-10-01', '2026-10-20');
        app(ConventionService::class)->enregistrerReglement($bordereau, 7000, 'virement', 'VIR-1');
        foreach ([1500, 800] as $montant) {
            $this->post(route('recouvrement.rejet', $bordereau), ['ligne_id' => $bordereau->lignes->first()->id, 'motif_categorie' => 'hors_delai', 'montant' => $montant, 'date_rejet' => '2026-10-20'])->assertSessionHas('success');
        }
        $this->post(route('recouvrement.rejet.traiter', RejetConvention::orderByDesc('montant')->first()), ['statut' => 'abandonne', 'suite_donnee' => 'Hors délai.']);
        $this->facture($this->patient(true, 'Cinq'));
        $this->payer($f4, 1000);

        // Le dépôt reçoit à crédit en dollars, en paie une part à un autre taux ; un don.
        $fournisseur = Fournisseur::create(['nom' => 'Pharmakina', 'est_actif' => true]);
        $produit = Medicament::create(['establishment_id' => $this->etab->id, 'denomination_commune' => 'Amoxicilline', 'dosage' => '500mg', 'forme' => 'gelule', 'est_actif' => true]);
        $depot = Officine::where('type', 'depot_central')->firstOrFail();
        foreach (['achat', 'don'] as $origine) {
            $this->post(route('grand-depot.receptions.store'), [
                'origine' => $origine, 'fournisseur_id' => $fournisseur->id, 'date_reception' => '2026-10-15', 'devise' => 'USD',
                'lignes' => [['medicament_id' => $produit->id, 'quantite' => 100, 'prix_unitaire_achat' => 2, 'lot' => 'L-'.$origine, 'date_peremption' => '2028-01-01']],
            ])->assertSessionHasNoErrors();
        }
        $reception = ReceptionStock::where('origine', 'achat')->firstOrFail();
        $med = RubriqueDepense::where('code', 'MED')->firstOrFail();
        $d = app(FinanceService::class)->enregistrerDepense(['date_depense' => '2026-10-20', 'rubrique_id' => $med->id, 'reception_id' => $reception->id, 'libelle' => 'Acompte fournisseur', 'montant' => 50, 'devise' => 'USD']);
        app(FinanceService::class)->approuver($d);
        app(FinanceService::class)->payer($d->fresh(), $this->caisse);

        // Des charges : une payée, une seulement approuvée, une en attente ; un transfert ; un bien.
        $ene = RubriqueDepense::where('code', 'ENE')->firstOrFail();
        foreach ([[30000, true, true], [20000, true, false], [999, false, false]] as [$montant, $approuver, $payer]) {
            $d = app(FinanceService::class)->enregistrerDepense(['date_depense' => '2026-10-19', 'rubrique_id' => $ene->id, 'libelle' => 'Carburant', 'montant' => $montant]);
            $approuver && app(FinanceService::class)->approuver($d);
            $payer && app(FinanceService::class)->payer($d->fresh(), $this->caisse);
        }
        app(FinanceService::class)->transferer($this->caisse, CompteTresorerie::where('type', 'banque')->firstOrFail(), 25000, null, null, '2026-10-20');
        $this->post(route('compta.immobilisations.store'), ['designation' => 'Échographe', 'categorie' => 'materiel_medical', 'date_acquisition' => '2026-07-10', 'valeur' => 6000000])->assertSessionHas('success');

        $this->assertLivresJustes();

        $c = app(ComptabiliteService::class);
        $this->assertEquals(1500, $c->soldeCompte('6510'), 'Le rejet abandonné est une perte.');
        $this->assertEquals(50000, $c->soldeCompte('6052'), 'Le carburant approuvé est une charge, payé ou non.');
        $this->assertEquals(-20000, $c->soldeCompte('4012'), 'Reste dû : la dépense approuvée, pas payée.');
        // Trois mois finis, au soixantième : juillet, août, septembre.
        $this->assertEquals(300000, $c->soldeCompte('6810'));
        $this->assertEquals(5700000, Immobilisation::firstOrFail()->valeurNette(Immobilisation::arrete()), 'Le registre dit comme les livres.');

        $etats = $c->etats('2026-01-01', '2026-12-31');
        $this->assertEqualsWithDelta($etats['total_actif'], $etats['total_passif'], 0.05);

        // Recalculer ne double rien.
        $avant = DB::table('lignes_ecriture')->count();
        $c->comptabiliser();
        $this->assertSame($avant, DB::table('lignes_ecriture')->count());

        foreach (['compta.tableau', 'compta.journal', 'compta.grand-livre', 'compta.balance', 'compta.etats', 'compta.controles', 'compta.plan', 'compta.immobilisations', 'compta.fournisseurs', 'finance.previsions', 'finance.budget', 'finance.tableau', 'finance.depenses'] as $page) {
            $this->get(route($page))->assertOk();
        }
        $this->get(route('compta.controles'))->assertSee('Les livres et le terrain disent la même chose.');
        $this->get(route('compta.etats', ['imprimer' => 1]))->assertOk()->assertSee('Bilan');
        foreach (['compta.journal', 'compta.balance', 'compta.grand-livre'] as $page) {
            $this->assertStringContainsString(';', $this->get(route($page, ['format' => 'csv', 'du' => '2026-01-01']))->assertOk()->streamedContent());
        }
        $this->artisan('dpi:comptabiliser')->assertSuccessful();
    }

    public function test_la_cloture_fige_les_ecritures(): void
    {
        $f = $this->facture($this->patient(false, 'Cloture'));
        $this->payer($f, 10000);
        $this->travelTo(Carbon::parse('2026-11-05 10:00:00'));

        $od = fn (string $date) => $this->post(route('compta.ecritures.store'), ['date_ecriture' => $date, 'journal' => 'OD', 'libelle' => 'Subvention reçue',
            'lignes' => [['compte' => '5210', 'debit' => 1000], ['compte' => '7110', 'credit' => 1000], ['compte' => '']]]);
        $od('2026-10-30')->assertSessionHas('success');
        $ecriture = Ecriture::where('est_automatique', false)->firstOrFail();

        $this->post(route('finance.cloturer'), ['mois' => '2026-10'])->assertSessionHas('error');
        $this->post(route('compta.ecritures.valider', $ecriture))->assertSessionHas('success');
        $this->post(route('finance.cloturer'), ['mois' => '2026-10'])->assertSessionHas('success');

        $this->assertSame(0, Ecriture::where('date_ecriture', '<=', '2026-10-31')->where('statut', 'brouillon')->count());
        $figees = Ecriture::where('statut', 'validee')->count();
        app(ComptabiliteService::class)->comptabiliser();
        $this->assertSame($figees, Ecriture::where('statut', 'validee')->count());
        $this->assertLivresTresorerie();

        $od('2026-10-29')->assertSessionHas('error');
        // Validée, l'écriture ne se modifie ni ne se supprime : on l'extourne.
        $this->delete(route('compta.ecritures.destroy', $ecriture))->assertSessionHas('error');
        $this->put(route('compta.ecritures.update', $ecriture), ['date_ecriture' => '2026-11-01', 'journal' => 'OD', 'libelle' => 'x', 'lignes' => [['compte' => '5210', 'debit' => 1], ['compte' => '7110', 'credit' => 1]]])->assertSessionHas('error');
        $this->assertDatabaseHas('lignes_ecriture', ['ecriture_id' => $ecriture->id, 'debit' => 1000]);
        $this->post(route('compta.ecritures.extourner', $ecriture))->assertSessionHas('success');
        $this->post(route('compta.ecritures.extourner', $ecriture))->assertSessionHas('error');
        $this->assertEquals(0, app(ComptabiliteService::class)->soldeCompte('7110'));
        $this->get(route('compta.ecritures.show', $ecriture))->assertOk()->assertSee('Annulée par');
    }

    private function assertLivresTresorerie(): void
    {
        $c = app(ComptabiliteService::class);
        $this->assertEqualsWithDelta(app(FinanceService::class)->solde($this->caisse), $c->soldeCompte('5710'), 0.01);
    }

    public function test_une_ecriture_desequilibree_est_refusee(): void
    {
        $this->post(route('compta.ecritures.store'), ['date_ecriture' => '2026-10-10', 'journal' => 'OD', 'libelle' => 'Erreur',
            'lignes' => [['compte' => '5210', 'debit' => 1000], ['compte' => '7110', 'credit' => 900]]])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'équilibrée'));
        $this->post(route('compta.ecritures.store'), ['date_ecriture' => '2026-10-10', 'journal' => 'OD', 'libelle' => 'Erreur',
            'lignes' => [['compte' => '999999', 'debit' => 1000], ['compte' => '7110', 'credit' => 1000]]])->assertSessionHasErrors();
        $this->assertSame(0, Ecriture::count());
        $this->get(route('compta.ecritures.create'))->assertOk();
    }

    public function test_une_piece_datee_d_un_mois_clos_passe_au_premier_jour_ouvert(): void
    {
        $this->travelTo(Carbon::parse('2026-11-05 10:00:00'));
        $this->post(route('finance.cloturer'), ['mois' => '2026-10'])->assertSessionHas('success');
        Immobilisation::create(['code' => 'IMM-9', 'designation' => 'Groupe électrogène', 'categorie' => 'autre', 'date_acquisition' => '2026-09-01', 'valeur' => 1200000, 'duree_mois' => 12]);
        app(ComptabiliteService::class)->comptabiliser();
        // Octobre est clos ; septembre, resté ouvert, reçoit le bien et sa dotation.
        $this->assertSame('2026-09-01', Ecriture::where('numero', 'IMMO-IMM-9')->firstOrFail()->date_ecriture->toDateString());
        $this->assertSame(0, Ecriture::where('journal', 'AM')->whereBetween('date_ecriture', ['2026-10-01', '2026-10-31'])->count());
        $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
        app(ComptabiliteService::class)->comptabiliser();
        // La dotation d'octobre se rattrape en novembre : trois mois en tout.
        $this->assertEquals(300000, app(ComptabiliteService::class)->soldeCompte('6810'));
    }

    // ── Budget ───────────────────────────────────────────────────────────

    public function test_depasser_le_budget_demande_un_motif(): void
    {
        $ene = RubriqueDepense::where('code', 'ENE')->firstOrFail();
        Budget::create(['annee' => 2026, 'rubrique_id' => $ene->id, 'montant_prevu_cdf' => 100000]);
        $finance = app(FinanceService::class);
        $a = $finance->enregistrerDepense(['date_depense' => '2026-10-10', 'rubrique_id' => $ene->id, 'libelle' => 'Carburant', 'montant' => 80000]);
        $b = $finance->enregistrerDepense(['date_depense' => '2026-10-11', 'rubrique_id' => $ene->id, 'libelle' => 'Carburant', 'montant' => 50000]);
        $this->post(route('finance.depenses.approuver', $a))->assertSessionHas('success');

        $ligne = $finance->budget(2026)->firstWhere('rubrique.id', $ene->id);
        $this->assertEquals([80000.0, 20000.0], [$ligne->engage, $ligne->disponible]);

        $this->get(route('finance.depenses'))->assertOk()->assertSee('Motif du dépassement');
        $this->post(route('finance.depenses.approuver', $b))->assertSessionHas('error', fn ($m) => str_contains($m, 'dépasse le budget'));
        $this->post(route('finance.depenses.approuver', $b), ['motif_depassement' => 'Coupure de la SNEL'])->assertSessionHas('success');
        $this->assertSame('depasse', $finance->budget(2026)->firstWhere('rubrique.id', $ene->id)->etat);
        $this->assertSame('Coupure de la SNEL', $b->fresh()->motif_depassement);

        $this->post(route('finance.budget.recettes'), ['annee' => 2026, 'recettes' => ['consultation' => 500000, 'inconnu' => 1]])->assertSessionHas('success');
        $this->assertSame(['consultation'], BudgetRecette::pluck('type')->all());
        $this->get(route('finance.budget'))->assertOk()->assertSee('dépassé');
    }

    public function test_les_previsions_partent_du_solde_et_comptent_les_echeances(): void
    {
        $this->caisse->update(['solde_initial' => 1000000]);
        $this->facture($this->patient(true, 'Prevue'));
        $b = app(ConventionService::class)->emettre($this->sonas, '2026-10-01', '2026-10-20');
        $b->update(['date_depot' => '2026-10-20']);
        $p = app(FinanceService::class)->previsions();
        $this->assertEquals(1000000, $p['depart']);
        // Trente jours après le dépôt : le règlement est attendu en novembre.
        $this->assertEquals(0, $p['lignes'][0]->entrees['assurances']);
        $this->assertEqualsWithDelta($b->fresh()->resteDu(), $p['lignes'][1]->entrees['assurances'], 0.05);
        $this->assertEqualsWithDelta(1000000 + $b->fresh()->resteDu(), $p['lignes']->last()->solde, 0.1);
    }

    // ── Droits ───────────────────────────────────────────────────────────

    public function test_chacun_ne_voit_que_ce_que_son_role_permet(): void
    {
        $comptable = $this->agent('comptable');
        foreach (['compta.tableau', 'compta.production', 'compta.creances', 'compta.journal', 'compta.balance', 'finance.previsions', 'finance.budget', 'paie.index'] as $r) {
            $this->actingAs($comptable)->get(route($r))->assertOk();
        }
        $this->actingAs($comptable)->get(route('personnel.absences'))->assertForbidden();
        $this->actingAs($comptable)->post(route('compta.comptabiliser'))->assertSessionHas('success');

        foreach (['infirmier', 'caissier', 'medecin'] as $role) {
            $u = $this->agent($role);
            foreach (['compta.tableau', 'compta.journal', 'compta.creances.patients', 'personnel.index', 'paie.index', 'finance.previsions'] as $r) {
                $this->actingAs($u)->get(route($r))->assertForbidden();
            }
            $this->actingAs($u)->post(route('compta.comptabiliser'))->assertForbidden();
        }
        // La direction lit les livres ; le directeur garde tous les écrans.
        $this->actingAs($this->agent('directeur'))->get(route('compta.etats'))->assertOk();
    }
}
