<?php

namespace Tests\Feature;

use App\Jobs\EnvoyerBulletin;
use App\Mail\BulletinPaieMail;
use App\Models\Agent;
use App\Models\AvanceSalaire;
use App\Models\BulletinPaie;
use App\Models\CategorieAgent;
use App\Models\CompteTresorerie;
use App\Models\Depense;
use App\Models\Establishment;
use App\Models\GradeAgent;
use App\Models\PeriodePaie;
use App\Models\RubriquePaie;
use App\Models\User;
use App\Services\ComptabiliteService;
use App\Services\EnvoiBulletinService;
use App\Services\PaieService;
use App\Services\ParametreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * La classification (M1, M2, M3…), le bulletin détaillé en francs ou en
 * dollars, et son envoi par courriel. Tous les montants sont inventés.
 */
class BulletinDePaieTest extends TestCase
{
    use RefreshDatabase;

    private User $rh;

    private User $directeur;

    private Establishment $etab;

    private CategorieAgent $infirmiers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-28 12:00:00'));
        $this->seed();
        $this->etab = Establishment::firstOrFail();
        $this->rh = $this->compte('gestionnaire_rh');
        $this->directeur = $this->compte('directeur');
        CompteTresorerie::whereIn('type', ['caisse', 'banque'])->update(['solde_initial' => 50000000]);
        $this->infirmiers = CategorieAgent::where('code', 'INF-A2')->firstOrFail();
        $this->infirmiers->update(['salaire_base' => 500000, 'devise' => 'CDF']);
        $this->actingAs($this->rh);
    }

    private function compte(string $role): User
    {
        $u = User::factory()->create(['establishment_id' => $this->etab->id]);
        $u->assignRole($role);

        return $u;
    }

    private function rubrique(string $code): string
    {
        return RubriquePaie::where('code', $code)->value('id');
    }

    private function grade(string $code): GradeAgent
    {
        return GradeAgent::where('code', $code)->firstOrFail();
    }

    private function agent(string $nom, array $de = []): Agent
    {
        return Agent::create($de + [
            'establishment_id' => $this->etab->id, 'matricule' => 'M-'.$nom, 'nom' => $nom, 'prenom' => 'Test', 'categorie_agent_id' => $this->infirmiers->id,
            'date_embauche' => '2020-01-01', 'regime' => 'contractuel', 'statut' => 'actif', 'mode_paiement' => 'especes', 'numero_cnss' => 'C-'.$nom,
        ]);
    }

    private function preparer(): PeriodePaie
    {
        $this->actingAs($this->rh)->post(route('paie.preparer'), ['mois' => '2026-10'])->assertSessionHas('success');

        return PeriodePaie::firstOrFail();
    }

    private function valider(PeriodePaie $p): void
    {
        app(PaieService::class)->regler(app(PaieService::class)->reglages(), true);
        $this->actingAs($this->directeur)->post(route('paie.valider', $p))->assertSessionHas('success');
    }

    private function du(Agent $agent): BulletinPaie
    {
        return BulletinPaie::where('agent_id', $agent->id)->firstOrFail();
    }

    private function brancherCourriel(): void
    {
        config(['mail.default' => 'smtp', 'mail.from.address' => 'paie@hopital.test']);
    }

    // ── Classification ───────────────────────────────────────────────────

    public function test_la_classification_passe_avant_la_categorie_et_apres_l_agent(): void
    {
        $this->infirmiers->baremes()->create(['rubrique_paie_id' => $this->rubrique('LOGT'), 'valeur' => 40000, 'devise' => 'CDF']);
        $this->infirmiers->baremes()->create(['rubrique_paie_id' => $this->rubrique('TRANS'), 'valeur' => 10000, 'devise' => 'CDF']);
        $m2 = $this->grade('M2');
        $this->put(route('personnel.classification.update', $m2), [
            'code' => 'm2', 'libelle' => 'Maîtrise 2', 'salaire_base' => 700000, 'devise' => 'CDF', 'unite' => 'mois', 'est_actif' => 1,
            'bareme' => [$this->rubrique('LOGT') => ['valeur' => 90000, 'devise' => 'CDF']],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $sans = $this->agent('SANS');
        $classe = $this->agent('CLASSE', ['grade_agent_id' => $m2->id]);
        $propre = $this->agent('PROPRE', ['grade_agent_id' => $m2->id, 'salaire_base' => 800000]);
        // M1 n'a pas de salaire : l'agent garde celui de sa catégorie.
        $muet = $this->agent('MUET', ['grade_agent_id' => $this->grade('M1')->id]);
        $etat = $this->agent('ETAT', ['grade_agent_id' => $m2->id, 'regime' => 'etat']);

        $p = $this->preparer();
        $this->assertEquals(
            [550000, 800000, 900000, 550000, 100000],
            array_map(fn ($a) => (float) $this->du($a)->brut, [$sans, $classe, $propre, $muet, $etat]),
        );
        $this->assertSame('M2 — Maîtrise 2', $this->du($classe)->grade_libelle);

        $parGrade = app(PaieService::class)->parGrade($p)->keyBy('libelle');
        $this->assertSame([3, 1, 1], [$parGrade['M2 — Maîtrise 2']->effectif, $parGrade['M1 — Maîtrise 1']->effectif, $parGrade['Sans classification']->effectif]);
        $this->assertEqualsWithDelta((float) $p->total_net, $parGrade->sum('net'), 0.01);

        $this->get(route('paie.show', $p))->assertOk()->assertSee('Par classification professionnelle');
        $this->get(route('paie.show', [$p, 'grade' => $m2->id]))->assertOk()->assertSee('PROPRE Test')->assertDontSee('MUET Test</a>', false);
        $this->get(route('paie.bulletins', [$p, 'grade' => $m2->id]))->assertOk()->assertSee('CLASSE')->assertDontSee('MUET');
        $this->get(route('personnel.show', $classe))->assertOk()->assertSee('M2')->assertSee("700\u{00A0}000 CDF")->assertSee("90\u{00A0}000\u{00A0}CDF")->assertDontSee("40\u{00A0}000\u{00A0}CDF");

        // Reclassé plus tard, son bulletin garde le niveau du mois.
        $this->grade('M2')->update(['libelle' => 'Renommée']);
        $this->assertSame('M2 — Maîtrise 2', $this->du($classe)->grade_libelle);
    }

    public function test_la_grille_se_complete_et_les_agents_se_classent_d_un_coup(): void
    {
        $this->assertSame(['M1', 'M2', 'M3'], GradeAgent::orderBy('ordre')->pluck('code')->all());
        $this->post(route('personnel.classification.store'), ['code' => ' m4 ', 'libelle' => 'Maîtrise 4', 'devise' => 'USD', 'unite' => 'jour', 'salaire_base' => 25])->assertSessionHas('success');
        $this->post(route('personnel.classification.store'), ['code' => 'M4', 'libelle' => 'Doublon', 'devise' => 'USD', 'unite' => 'jour'])->assertSessionHasErrors('code');
        $m4 = $this->grade('M4');
        $this->assertTrue($m4->par_jour);

        [$a, $b, $c] = [$this->agent('ALPHA'), $this->agent('BETA'), $this->agent('GAMMA')];
        $this->post(route('personnel.classer'), ['agents' => [$a->id, $b->id], 'grade_agent_id' => $m4->id])->assertSessionHas('success');
        $this->assertSame([$m4->id, $m4->id, null], [$a->fresh()->grade_agent_id, $b->fresh()->grade_agent_id, $c->fresh()->grade_agent_id]);
        $this->post(route('personnel.classer'), ['agents' => [$b->id], 'grade_agent_id' => 'aucune'])->assertSessionHas('success');
        $this->assertNull($b->fresh()->grade_agent_id);
        $this->post(route('personnel.classer'), ['grade_agent_id' => $m4->id])->assertSessionHasErrors('agents');

        $this->get(route('personnel.index', ['grade' => $m4->id]))->assertOk()->assertSee('ALPHA')->assertDontSee('GAMMA');
        $this->get(route('personnel.index', ['grade' => 'aucune']))->assertOk()->assertSee('GAMMA')->assertDontSee('ALPHA');
        $this->get(route('personnel.classification', ['modifier' => $m4->id]))->assertOk()->assertSee('25,00 USD par jour');
        $this->get(route('personnel.categories'))->assertOk()->assertSee('par jour payé');

        // Un infirmier ne touche ni à la grille, ni aux autres.
        $this->actingAs($this->compte('infirmier'));
        $this->get(route('personnel.classification'))->assertForbidden();
        $this->post(route('personnel.classer'), ['agents' => [$a->id], 'grade_agent_id' => 'aucune'])->assertForbidden();
        $this->post(route('personnel.classification.store'), ['code' => 'X', 'libelle' => 'X', 'devise' => 'CDF', 'unite' => 'mois'])->assertForbidden();
    }

    // ── Bulletin en dollars ──────────────────────────────────────────────

    /** Trente dollars par jour, un complément, une annuité, une quinzaine… */
    private function agentEnDollars(array $de = []): Agent
    {
        app(ParametreService::class)->ecrire('taux_change', ['CDF' => 1, 'USD' => 2500, 'EUR' => 2700]);
        $m3 = $this->grade('M3');
        $m3->update(['salaire_base' => 30, 'devise' => 'USD', 'par_jour' => true]);
        foreach ([['COMPL', 5.5], ['ANNU', 1], ['LOGT', 150], ['TRANS', 30], ['CSOLI', 5], ['CSOCI', 20]] as [$code, $valeur]) {
            $m3->baremes()->create(['rubrique_paie_id' => $this->rubrique($code), 'valeur' => $valeur, 'devise' => 'USD']);
        }

        return $this->agent('DOLLAR', $de + ['grade_agent_id' => $m3->id, 'devise_paie' => 'USD', 'mode_paiement' => 'virement', 'banque' => 'Banque', 'numero_compte' => '0001']);
    }

    public function test_un_bulletin_en_dollars_detaille_chaque_ligne_et_arrondit_le_net(): void
    {
        $a = $this->agentEnDollars();
        AvanceSalaire::create(['numero' => 'AVS-1', 'agent_id' => $a->id, 'date_demande' => '2026-10-14', 'montant' => 300 * 2500, 'mensualites' => 1, 'premiere_retenue' => '2026-10', 'type' => 'quinzaine', 'statut' => 'versee']);
        $franc = $this->agent('FRANC');
        $p = $this->preparer();
        $b = $this->du($a);

        $usd = fn (string $code) => $b->enDevise($b->lignes()->where('code', $code)->value('montant'));
        // 26 × 30 ; 26 × 5,50 ; six ans à 1 % ; logement et transport tels quels.
        $this->assertSame([780.0, 143.0, 46.8, 150.0, 30.0], array_map($usd, ['BASE', 'COMPL', 'ANNU', 'LOGT', 'TRANS']));
        $this->assertEquals(969.8, $b->enDevise($b->base_cnss));
        $this->assertSame([48.49, 300.0, 5.0, 20.0], array_map($usd, ['CNSS', 'QUINZ', 'CSOLI', 'CSOCI']));
        $this->assertEquals(921.31, $b->enDevise($b->base_imposable));
        // 27 639 300 FC par an : 58 320 + 2 948 400 + 1 811 790, sur douze mois, au taux de 2 500.
        $this->assertEquals(160.62, $usd('IPR'));
        // 1 149,80 de gains, 534,11 de retenues : 615,69, arrondi au dollar.
        $this->assertEquals([616, 1540000, 'USD', 2500], [(float) $b->net_devise, (float) $b->net, $b->devise, (float) $b->taux_change]);
        $this->assertEqualsWithDelta((float) $b->net, (float) $b->brut - $b->totalRetenues(), 0.01);

        $page = $this->get(route('paie.bulletin', $b))->assertOk();
        foreach (['Salaire journalier', '26,00', '30,00', '780,00', 'Complément de salaire', '5,50', 'Annuité (6 ans)', 'Quinzaine', 'CNSS 5 %', "1\u{00A0}149,80", '534,11', 'Plafond CNSS', '969,80', 'Base imposable', '921,31', '616,00', 'Dollar américain', 'M3 — Maîtrise 3'] as $texte) {
            $page->assertSee($texte);
        }
        // Le bulletin d'un collègue payé en francs reste en francs.
        $this->assertEquals(['CDF', 500000], [$this->du($franc)->devise, (float) $this->du($franc)->brut]);

        // La banque reçoit des dollars, les livres des francs.
        $this->valider($p);
        $d = Depense::where('origine', 'paie')->where('devise', 'USD')->sole();
        $this->assertEquals([616, 1540000], [(float) $d->montant, (float) $d->montant_cdf]);
        $this->assertEqualsWithDelta((float) $p->fresh()->total_brut + (float) $p->fresh()->total_charges_patronales - 750000, (float) $p->depenses()->sum('montant_cdf'), 0.05);
        $c = app(ComptabiliteService::class);
        $c->comptabiliser();
        foreach ($c->controles() as $controle) {
            // L'avance de ce test est posée sans versement : son compte ne se contrôle pas ici.
            if (! str_contains(mb_strtolower($controle->libelle), 'avance')) {
                $this->assertEqualsWithDelta(0, $controle->ecart, 0.05, $controle->libelle);
            }
        }
        $csv = $this->get(route('paie.paiements', [$p, 'mode' => 'virement', 'format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('616', $csv);
        $this->assertStringContainsString('USD', $csv);
        $this->get(route('paie.paiements', [$p, 'mode' => 'virement']))->assertOk()->assertSee("616,00\u{00A0}USD");
    }

    public function test_les_reglages_du_bulletin_se_changent_sans_deconfirmer_les_taux(): void
    {
        $paie = app(PaieService::class);
        $formulaire = collect(PaieService::PARAMETRES)->except('ipr_tranches')->all() + ['tranches' => PaieService::PARAMETRES['ipr_tranches']];
        $this->actingAs($this->directeur)->post(route('paie.reglages.store'), $formulaire + ['confirmer' => 1])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->post(route('paie.reglages.store'), ['jours_mois' => 0, 'arrondi_cdf' => 50] + $formulaire)->assertSessionHasNoErrors();
        $this->assertNotNull($paie->confirmation());

        // Zéro : les 27 jours ouvrables d'octobre. Et le net tombe sur un billet de 50 FC.
        $a = $this->agent('BILLET', ['salaire_base' => 333333]);
        $p = $this->preparer();
        $b = $this->du($a);
        $this->assertEquals([27, 27], [(float) $b->jours_ouvrables, (float) $b->jours_payes]);
        $this->assertSame(0.0, fmod((float) $b->net, 50));
        $this->assertNotEquals(0, (float) $b->arrondi);
        $this->assertEqualsWithDelta((float) $b->net, (float) $b->brut - $b->totalRetenues(), 0.01);

        // Un taux légal modifié, lui, est à confirmer de nouveau.
        $this->actingAs($this->directeur)->post(route('paie.reglages.store'), ['inpp' => 2] + $formulaire)->assertSessionHasNoErrors();
        $this->assertNull($paie->confirmation());
        $this->get(route('paie.reglages'))->assertOk()->assertSee('MAIL_HOST');
    }

    // ── Envoi ────────────────────────────────────────────────────────────

    public function test_les_bulletins_partent_en_pdf_a_ceux_qui_ont_une_adresse(): void
    {
        Mail::fake();
        $a = $this->agent('AVEC', ['email' => 'avec@exemple.test']);
        $sans = $this->agent('SANS');
        $p = $this->preparer();

        // Ni avant validation, ni sans messagerie : l'écran ne prétend jamais avoir envoyé.
        $this->brancherCourriel();
        $this->post(route('paie.envoyer', $p))->assertSessionHas('error', fn ($m) => str_contains($m, 'pas validée'));
        $this->valider($p);
        config(['mail.default' => 'log']);
        $this->post(route('paie.envoyer', $p))->assertSessionHas('error', fn ($m) => str_contains($m, 'pas encore réglé'));
        $this->get(route('paie.show', $p))->assertOk()->assertSee('Régler l\'envoi par courriel', false);
        Mail::assertNothingSent();

        $this->brancherCourriel();
        $this->get(route('paie.show', $p))->assertOk()->assertSee('Envoyer 1 bulletin(s)')->assertSee('1 agent(s) sans adresse');
        $this->post(route('paie.envoyer', $p))->assertSessionHas('success');
        Mail::assertSent(BulletinPaieMail::class, 1);
        Mail::assertSent(BulletinPaieMail::class, function (BulletinPaieMail $m) {
            $m->assertHasSubject('Votre bulletin de paie — octobre 2026');
            $piece = $m->attachments()[0];
            $this->assertSame('bulletin-2026-10-m-avec.pdf', $piece->as);
            $this->assertStringStartsWith('%PDF-', $piece->attachWith(fn () => '', fn ($donnees) => $donnees()));
            // Le message ne dit pas combien il gagne.
            $m->assertDontSeeInHtml("\u{00A0}000");

            return $m->hasTo('avec@exemple.test');
        });
        $this->assertSame(['envoye', 'avec@exemple.test'], [$this->du($a)->envoi_statut, $this->du($a)->envoi_adresse]);
        $this->assertNull($this->du($sans)->envoi_statut);

        // Pas deux fois le même, sauf à le demander pour un agent.
        $this->post(route('paie.envoyer', $p));
        Mail::assertSent(BulletinPaieMail::class, 1);
        $this->post(route('paie.bulletin.envoyer', $this->du($a)))->assertSessionHas('success');
        Mail::assertSent(BulletinPaieMail::class, 2);
        $this->post(route('paie.bulletin.envoyer', $this->du($sans)))->assertSessionHas('error');

        $this->actingAs($this->compte('infirmier'))->post(route('paie.envoyer', $p))->assertForbidden();
        $this->post(route('paie.bulletin.envoyer', $this->du($a)))->assertForbidden();
        $this->get(route('paie.bulletin.pdf', $this->du($a)))->assertForbidden();
    }

    public function test_un_envoi_rate_se_voit_et_une_paie_rouverte_n_envoie_rien(): void
    {
        $a = $this->agent('AVEC', ['email' => 'avec@exemple.test']);
        $p = $this->preparer();
        $this->valider($p);

        // Personne n'écoute sur ce port : l'erreur se note sur le bulletin.
        config(['mail.default' => 'smtp', 'mail.from.address' => 'paie@hopital.test', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 9, 'mail.mailers.smtp.timeout' => 2]);
        $this->post(route('paie.envoyer', $p))->assertSessionHas('success');
        $this->assertSame('echec', $this->du($a)->envoi_statut);
        $this->assertNotEmpty($this->du($a)->envoi_erreur);
        $this->get(route('paie.show', [$p, 'envoi' => 'echec']))->assertOk()->assertSee('1 en échec')->assertSee('AVEC');
        $this->post(route('paie.reglages.essai'), ['adresse' => 'moi@exemple.test'])->assertSessionHas('error', fn ($m) => str_contains($m, 'échoué'));

        // Mis en file, puis la paie est rouverte : rien ne part.
        Queue::fake();
        $this->post(route('paie.envoyer', $p));
        Queue::assertPushed(EnvoyerBulletin::class, 1);
        $b = $this->du($a);
        $this->post(route('paie.rouvrir', $p), ['motif' => 'Erreur'])->assertSessionHas('success');
        Mail::fake();
        (new EnvoyerBulletin($b->id))->handle(app(EnvoiBulletinService::class));
        Mail::assertNothingSent();
        $this->assertNull($b->fresh()->envoi_statut);
    }

    public function test_l_agent_telecharge_le_sien_et_lui_seul(): void
    {
        $compte = $this->compte('infirmier');
        $a = $this->agent('MOI', ['user_id' => $compte->id]);
        $p = $this->preparer();
        $b = $this->du($a);
        $this->actingAs($compte)->get(route('compte.bulletin.pdf', $b))->assertForbidden();
        $this->valider($p);

        $r = $this->actingAs($compte)->get(route('compte.bulletin.pdf', $b))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $r->getContent());
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $this->get(route('compte.dossier'))->assertOk()->assertSee(route('compte.bulletin.pdf', $b), false);
        $this->actingAs($this->compte('infirmier'))->get(route('compte.bulletin.pdf', $b))->assertForbidden();
    }
}
