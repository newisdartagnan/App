<?php

namespace Tests\Feature;

use App\Models\Establishment;
use App\Models\Facture;
use App\Models\Paiement;
use App\Models\Patient;
use App\Models\Service;
use App\Models\TransfertService;
use App\Models\TypeExamen;
use App\Models\User;
use App\Models\Visit;
use App\Services\LaboratoireService;
use App\Services\PilotageService;
use App\Services\StatistiqueService;
use App\Support\Graphique;
use App\Support\PeriodeStatistique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Les graphiques de pilotage : la période comparée, les lits nuit par nuit,
 * l'argent réellement reçu, et la liste derrière chaque chiffre.
 */
class StatistiquesGraphiquesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Establishment $etab;

    private Patient $femme;

    private Patient $enfant;

    protected function setUp(): void
    {
        parent::setUp();
        // Un jeudi 22 à 14 h 30 : ni le jour ni l'heure du test ne comptent.
        $this->travelTo(Carbon::parse('2026-10-22 14:30:00'));
        $this->seed();
        $this->admin = User::where('email', 'admin@dpi-rdc.local')->firstOrFail();
        $this->etab = Establishment::firstOrFail();
        $this->actingAs($this->admin);
        $this->femme = $this->patient('Chantal', 'F', '1996-03-02');
        $this->enfant = $this->patient('Junior', 'M', '2023-05-10');
    }

    private function patient(string $prenom, string $sexe, string $ne): Patient
    {
        return Patient::create(['establishment_id' => $this->etab->id, 'dossier_number' => 'PAT-S-'.$prenom, 'nom' => 'LUMBALA', 'prenom' => $prenom,
            'sexe' => $sexe, 'date_naissance' => $ne, 'type_prise_en_charge' => 'prive']);
    }

    private function visite(string $entree, string $type = 'consultation_externe', array $plus = [], ?Patient $patient = null): Visit
    {
        return Visit::create($plus + ['patient_id' => ($patient ?? $this->femme)->id, 'establishment_id' => $this->etab->id, 'user_id' => $this->admin->id,
            'type' => $type, 'statut' => 'en_cours', 'date_entree' => $entree, 'motif_consultation' => 'Motif secret']);
    }

    private function agent(string $role): User
    {
        $u = User::factory()->create(['establishment_id' => $this->etab->id]);
        $u->assignRole($role);

        return $u;
    }

    private function graphique(array $tableau, string $titre): Graphique
    {
        return collect($tableau['graphiques'])->first(fn ($g) => str_starts_with($g->titre, $titre)) ?? $this->fail("Pas de graphique « {$titre} ».");
    }

    // ── La période ──────────────────────────────────────────────────────

    public function test_un_mois_entame_se_compare_au_meme_debut_du_mois_d_avant(): void
    {
        $p = new PeriodeStatistique('2026-10-01', '2026-10-31');
        $this->assertSame(['2026-10-22', '2026-09-01', '2026-09-22'], [$p->au->toDateString(), $p->avantDu->toDateString(), $p->avantAu->toDateString()]);

        // Un mois entier se compare à un mois entier, même plus court.
        $mars = new PeriodeStatistique('2026-03-01', '2026-03-31');
        $this->assertSame(['2026-02-01', '2026-02-28'], [$mars->avantDu->toDateString(), $mars->avantAu->toDateString()]);

        // Sept jours se comparent aux sept jours d'avant.
        $semaine = new PeriodeStatistique('2026-10-16', '2026-10-22');
        $this->assertSame(['2026-10-09', '2026-10-15'], [$semaine->avantDu->toDateString(), $semaine->avantAu->toDateString()]);

        $an = new PeriodeStatistique('2026-10-01', '2026-10-22', 'annee');
        $this->assertSame(['2025-10-01', '2025-10-22'], [$an->avantDu->toDateString(), $an->avantAu->toDateString()]);
        $this->assertFalse((new PeriodeStatistique('2026-10-01', '2026-10-22', 'aucune'))->compare());
    }

    public function test_la_journee_en_cours_se_compare_a_la_meme_heure_la_veille(): void
    {
        $this->visite('2026-10-21 09:00');
        $this->visite('2026-10-21 18:00');
        $this->visite('2026-10-22 10:00');

        $jour = new PeriodeStatistique('2026-10-22', '2026-10-22');
        $this->assertEquals([1, 1], [$this->total($jour)->n, $this->total($jour)->avant]);

        // La courbe de la veille, elle, va jusqu'au soir ; celle du jour s'arrête à l'heure qu'il est.
        [$ici, $la] = app(StatistiqueService::class)->serie($jour);
        $this->assertSame([1.0, 1.0], [$la[9], $la[18]]);
        $this->assertSame([1.0, 0.0, null], [$ici[10], $ici[14], $ici[15]]);

        $this->get(route('statistiques.index', ['debut' => '2026-10-22', 'fin' => '2026-10-22']))->assertOk()
            ->assertSee('comparé au 21 octobre 2026, à la même heure', false);
    }

    private function total(PeriodeStatistique $p): object
    {
        $l = app(StatistiqueService::class)->compter('type', $p);

        return (object) ['n' => $l->sum('n'), 'avant' => $l->sum('avant')];
    }

    public function test_une_periode_d_avant_sans_dossiers_est_annoncee(): void
    {
        $this->visite('2026-10-01 09:00');
        $this->get(route('statistiques.index'))->assertOk()->assertSee('Les premiers dossiers datent du 1er octobre 2026 : il n\'y a rien à comparer.');

        $this->visite('2026-09-10 09:00');
        $this->get(route('statistiques.index'))->assertSee('la période d\'avant est incomplète');

        $this->visite('2026-08-10 09:00');
        $this->get(route('statistiques.index'))->assertDontSee('Les premiers dossiers', false);
    }

    public function test_des_dates_illisibles_rendent_le_mois_en_cours(): void
    {
        $this->visite('2026-10-05 09:00');
        foreach (['?debut=2026-13-45&fin=demain', '?debut[]=1&fin[]=2&comparer[]=x&onglet[]=labo', '?debut=2026-10-22&fin=2026-10-01', '?debut=0001-01-01'] as $q) {
            $this->get('/statistiques'.$q)->assertOk()->assertSee('Du 1er au 22 octobre 2026');
        }
    }

    // ── Les lits, nuit par nuit ─────────────────────────────────────────

    public function test_les_lits_se_comptent_chaque_nuit_et_suivent_les_transferts(): void
    {
        [$a, $b] = Service::whereHas('lits')->take(2)->get()->all();
        // Du 5 au 8, passé de A à B le 7 : 5 et 6 chez A, 7 chez B, parti le 8.
        $sejour = $this->visite('2026-10-05 16:00', 'hospitalisation', ['service_id' => $b->id, 'statut' => 'termine', 'date_sortie' => '2026-10-08 10:00', 'mode_sortie' => 'gueri']);
        TransfertService::create(['visit_id' => $sejour->id, 'service_source_id' => $a->id, 'service_destination_id' => $b->id, 'demandeur_nom' => 'Dr', 'motif' => 'Suite', 'user_id' => $this->admin->id, 'transfere_a' => '2026-10-07 09:00']);
        // Encore là aujourd'hui, entré avant la période.
        $this->visite('2026-09-28 08:00', 'hospitalisation', ['service_id' => $a->id], $this->enfant);
        // Entré et sorti le même jour : aucune nuit.
        $this->visite('2026-10-06 08:00', 'hospitalisation', ['service_id' => $a->id, 'statut' => 'termine', 'date_sortie' => '2026-10-06 17:00']);

        $p = new PeriodeStatistique('2026-10-01', '2026-10-22');
        $r = app(StatistiqueService::class)->recensement($p->du, $p->au);
        $this->assertSame([1, 1, 1, 1, 2, 2, 1, 1], array_slice($r[$a->id], 0, 8));
        $this->assertSame([0, 0, 0, 0, 0, 0, 1, 0], array_slice($r[$b->id], 0, 8));
        $this->assertSame(22 + 3, array_sum(array_map('array_sum', $r)));

        // La case du tableau et la liste qu'elle ouvre disent la même chose.
        $this->get(route('statistiques.dossiers', ['quoi' => 'presents', 'jour' => '2026-10-06', 'service' => $a->id]))->assertOk()
            ->assertSee('PAT-S-Chantal')->assertSee('PAT-S-Junior')->assertSee('la nuit du 6 octobre 2026');
        $this->get(route('statistiques.dossiers', ['quoi' => 'presents', 'jour' => '2026-10-07', 'service' => $b->id]))->assertOk()
            ->assertSee('PAT-S-Chantal')->assertDontSee('PAT-S-Junior');
    }

    public function test_un_patient_oublie_au_lit_est_signale(): void
    {
        $this->get(route('statistiques.index', ['onglet' => 'occupation']))->assertDontSee('depuis plus de trois mois');
        $this->visite('2026-05-02 08:00', 'hospitalisation');

        $this->get(route('statistiques.index', ['onglet' => 'occupation']))->assertOk()->assertSee('1 patient(s) notés hospitalisés depuis plus de trois mois');
        $this->get(route('statistiques.dossiers', ['quoi' => 'oublies']))->assertOk()->assertSee('PAT-S-Chantal');
    }

    // ── La liste derrière un chiffre ────────────────────────────────────

    public function test_chaque_barre_ouvre_exactement_les_dossiers_qu_elle_compte(): void
    {
        $service = Service::whereHas('lits')->firstOrFail();
        $this->visite('2026-10-05 08:15');
        $this->visite('2026-10-12 08:40', 'urgence', [], $this->enfant);
        $this->visite('2026-10-12 11:00', 'hospitalisation', ['service_id' => $service->id]);
        $this->visite('2026-09-12 11:00');

        $t = app(PilotageService::class)->activite(new PeriodeStatistique('2026-10-01', '2026-10-22'), true);
        $vus = 0;
        foreach ($t['graphiques'] as $g) {
            foreach ($g->series as $rang => $s) {
                foreach ($s['valeurs'] as $i => $n) {
                    $bulle = match (true) {
                        $g->forme === 'carte' => $g->bulleCase($rang, $i), $g->forme === 'pyramide' => $g->bullePyramide($rang, $i),
                        $rang === 0 => $g->bulle($i), default => [],
                    };
                    $n = $g->forme === 'colonnes' ? $g->totaux()[$i] : $n;
                    if (! isset($bulle['u']) || $n <= 0) {
                        continue;
                    }
                    // Les lundis 5, 12 et 19 : la carte montre une moyenne, la liste le total.
                    $attendu = $g->forme === 'carte' ? 2 : (int) $n;
                    if ($g->forme !== 'carte' || $n > 0.5) {
                        $this->get($bulle['u'])->assertOk()->assertSee("<strong>{$attendu}</strong> dossier(s)", false);
                        $vus++;
                    }
                }
            }
        }
        $this->assertGreaterThan(8, $vus);
    }

    public function test_un_bon_de_trois_analyses_ne_compte_qu_une_fois_dans_son_unite(): void
    {
        $types = TypeExamen::where('domaine', 'labo')->where('est_actif', true)->take(8)->pluck('id')->all();
        app(LaboratoireService::class)->prescrireExamens($this->visite('2026-10-05 08:15'), $types, 'labo');
        app(LaboratoireService::class)->prescrireExamens($this->visite('2026-10-06 08:15'), [$types[0]], 'labo');

        $t = app(PilotageService::class)->examens('labo', new PeriodeStatistique('2026-10-01', '2026-10-22'), true);
        foreach (['Par unité', 'Examens les plus demandés', 'Où en sont', 'Bons d\'analyse'] as $titre) {
            $g = $this->graphique($t, $titre);
            $this->assertFalse($g->vide());
            foreach ($g->series[0]['valeurs'] as $i => $n) {
                if ($n > 0) {
                    $this->assertLessThanOrEqual(2, $n);
                    $this->get($g->bulle($i)['u'])->assertOk()->assertSee('<strong>'.(int) $n.'</strong> dossier(s)', false);
                }
            }
        }
    }

    public function test_la_liste_ne_montre_ni_motif_ni_dossier_a_qui_n_y_a_pas_droit(): void
    {
        $this->visite('2026-10-05 08:15');
        $this->get(route('statistiques.dossiers'))->assertOk()->assertSee('PAT-S-Chantal')->assertDontSee('Motif secret');

        // Les ressources humaines voient les courbes, pas les patients.
        $rh = $this->agent('gestionnaire_rh');
        $this->assertFalse($rh->can('patient.view'));
        $this->actingAs($rh)->get(route('statistiques.dossiers'))->assertForbidden();
        $this->actingAs($rh)->get(route('statistiques.index'))->assertOk()->assertDontSee('/statistiques/dossiers', false);
    }

    // ── L'argent ────────────────────────────────────────────────────────

    public function test_les_recettes_sont_l_argent_recu_et_se_lisent_avec_le_droit(): void
    {
        $facture = Facture::create(['numero_facture' => 'FAC-S-1', 'visit_id' => $this->visite('2026-10-05 08:15')->id, 'patient_id' => $this->femme->id, 'establishment_id' => $this->etab->id, 'user_id' => $this->admin->id,
            'type_prise_en_charge' => 'prive', 'total_ht' => 50000, 'total_ttc' => 50000, 'patient_part' => 50000, 'assurance_part' => 0, 'devise' => 'CDF', 'taux_change' => 1, 'statut' => 'partiellement_payee', 'date_facture' => '2026-10-05 08:20']);
        Paiement::create(['facture_id' => $facture->id, 'caissier_id' => $this->admin->id, 'date_paiement' => '2026-10-06 09:00', 'montant' => 20000, 'devise' => 'CDF', 'taux_change' => 1, 'montant_cdf' => 20000, 'mode_paiement' => 'mobile_money']);

        $t = app(PilotageService::class)->recettes(new PeriodeStatistique('2026-10-01', '2026-10-22'), true);
        $this->assertSame(['Encaissé', 'Facturé', 'Reste dû par les patients', 'Dépenses payées'], array_column($t['chiffres'], 'libelle'));
        $this->assertSame([20000.0, 50000.0], [array_sum($this->graphique($t, 'Argent encaissé')->series[0]['valeurs']), array_sum($this->graphique($t, 'Facturé et encaissé')->series[1]['valeurs'])]);
        $this->assertStringContainsString('30', $t['chiffres'][2]['valeur']);
        $this->assertSame('Mobile money', $this->graphique($t, 'Encaissé par mode')->etiquettes[0]['long']);

        $this->get(route('statistiques.index', ['onglet' => 'recettes']))->assertOk()->assertSee('Argent encaissé par jour');
        $labo = $this->agent('laborantin');
        $this->actingAs($labo)->get(route('statistiques.index'))->assertOk()->assertDontSee('onglet=recettes', false)->assertDontSee('Encaissé');
        $this->actingAs($labo)->get(route('statistiques.index', ['onglet' => 'recettes']))->assertForbidden();
        $this->actingAs($labo)->get(route('statistiques.index', ['onglet' => 'recettes', 'format' => 'csv']))->assertForbidden();
    }

    // ── Le dessin ───────────────────────────────────────────────────────

    public function test_chaque_onglet_se_dessine_vide_ou_plein_a_tous_les_pas(): void
    {
        $periodes = [['2026-10-22', '2026-10-22'], ['2026-10-16', '2026-10-22'], ['2026-07-23', '2026-10-22'], ['2026-01-01', '2026-10-22'], ['2026-02-01', '2026-02-28']];
        foreach ([false, true] as $plein) {
            if ($plein) {
                $this->visite('2026-10-05 08:15');
                $this->visite('2026-10-22 08:15', 'hospitalisation');
            }
            foreach (['activite', 'occupation', 'labo', 'imagerie', 'pharmacie', 'recettes'] as $onglet) {
                foreach ($periodes as [$du, $au]) {
                    $this->get(route('statistiques.index', ['onglet' => $onglet, 'debut' => $du, 'fin' => $au]))->assertOk();
                }
            }
        }
        $this->get(route('statistiques.index'))->assertSee('data-bulle=', false)->assertSee('Voir les chiffres')->assertSee('<polyline', false);
    }

    public function test_les_reperes_de_l_axe_sont_des_nombres_ronds(): void
    {
        $p = new PeriodeStatistique('2026-10-16', '2026-10-22');
        $axe = fn (array $v, string $unite = 'nombre') => Graphique::courbe('T', 'N', $p, [$v, null], $unite)->echelle();

        $this->assertSame([0.0, 20.0, 40.0, 60.0, 80.0], array_map('floatval', $axe([78, 0, 0, 0, 0, 0, 0])['reperes']));
        // Trois patients ne se graduent pas par trois quarts.
        $this->assertSame([0.0, 1.0, 2.0, 3.0], array_map('floatval', $axe([3, 0, 0, 0, 0, 0, 0])['reperes']));
        $this->assertEquals(100.0, $axe([92, 0, 0, 0, 0, 0, 0], 'pourcent')['max']);
    }

    public function test_un_mois_court_garde_tous_les_jours_du_mois_long(): void
    {
        $this->visite('2026-01-30 09:00');
        $p = new PeriodeStatistique('2026-02-01', '2026-02-28');
        $g = Graphique::courbe('Admissions', 'Admissions', $p, app(StatistiqueService::class)->serie($p));

        $this->assertCount(31, $g->etiquettes);
        $this->assertSame([null, 1.0], [$g->series[0]['valeurs'][29], $g->series[1]['valeurs'][29]]);
    }

    // ── Le fichier ──────────────────────────────────────────────────────

    public function test_le_fichier_reprend_chaque_graphique_de_l_onglet(): void
    {
        Service::whereHas('lits')->firstOrFail()->update(['nom' => '=1+1']);
        $this->visite('2026-10-05 08:15', 'urgence', ['service_id' => Service::where('nom', '=1+1')->value('id')]);
        $this->visite('2026-09-05 08:15');

        $r = $this->get(route('statistiques.index', ['format' => 'csv']))->assertOk();
        $this->assertStringContainsString('statistiques_activite_2026-10-01_2026-10-22.csv', $r->headers->get('Content-Disposition'));
        $csv = $r->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        foreach (['comparé à la période du 1er au 22 septembre 2026', 'Admissions;1;"contre 1"', 'Admissions par jour', 'Par type de passage', 'Heures d\'affluence', 'Qui vient', 'Par médecin'] as $attendu) {
            $this->assertStringContainsString($attendu, $csv);
        }
        $this->assertStringContainsString('"Lundi 5 octobre 2026";1;', $csv);
        // Un nom ne doit pas devenir une formule dans Excel.
        $this->assertStringContainsString("'=1+1;1;0", $csv);
    }
}
