<?php

namespace Tests\Feature;

use App\Models\Establishment;
use App\Models\Grossesse;
use App\Models\Medicament;
use App\Models\Patient;
use App\Models\User;
use App\Services\AideCliniqueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * L'assistant intégré : repérage, chiffres, patients, stock, aide au
 * diagnostic et contrôle d'ordonnance — tout en local, jamais sur Internet.
 */
class AssistantLocalTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // Toute requête réseau sortante ferait échouer le test.
        Http::preventStrayRequests();
        $this->seed();
        $this->admin = User::where('email', 'admin@dpi-rdc.local')->firstOrFail();
        $this->actingAs($this->admin);
    }

    private function demander(string $q, ?User $u = null): array
    {
        return $this->actingAs($u ?? $this->admin)->postJson(route('assistant.demander'), ['question' => $q])->assertOk()->json();
    }

    public function test_page_et_presentation(): void
    {
        $this->get(route('assistant.index'))->assertOk()->assertSee('sans Internet')->assertSee('Où enregistrer un nouveau patient ?');
        $this->assertSame('presentation', $this->demander('Bonjour')['type']);
    }

    public function test_reperage_dans_l_application(): void
    {
        $r = $this->demander('Où enregistrer un nouveau patient ?');
        $this->assertSame('reperage', $r['type']);
        $this->assertSame(route('patients.index'), $r['liens'][0][1]);

        $r = $this->demander('comment faire un inventaire du dépôt');
        $this->assertContains(route('grand-depot.tableau'), array_column($r['liens'], 1));

        foreach (['où voir les créances échues ?' => 'compta.creances', 'comment préparer la paie des agents' => 'paie.index',
            'où est le bilan comptable' => 'compta.journal', 'je cherche le budget' => 'finance.budget'] as $question => $route) {
            $this->assertContains(route($route), array_column($this->demander($question)['liens'], 1), $question);
        }

        $r = $this->demander('je cherche la sauvegarde de la base');
        $this->assertContains(route('maintenance.index'), array_column($r['liens'], 1));
    }

    public function test_le_reperage_respecte_les_droits(): void
    {
        $caissier = User::factory()->create(['establishment_id' => Establishment::value('id')]);
        $caissier->assignRole('caissier');
        $r = $this->demander('où faire la sauvegarde ?', $caissier);
        $this->assertSame([], $r['liens']);
        $this->assertStringContainsString('votre rôle n\'y donne pas accès', $r['texte']);

        $this->assertSame('refus', $this->demander('stock de paracétamol', $caissier)['type']);
    }

    public function test_chiffres_patient_et_stock(): void
    {
        $r = $this->demander('Combien de lits libres ?');
        $this->assertSame('chiffres', $r['type']);
        $this->assertMatchesRegularExpression('/\d+ lit\(s\) libre/', $r['lignes'][0]);

        $p = Patient::create(['establishment_id' => Establishment::value('id'), 'dossier_number' => 'PAT-2026-777777',
            'nom' => 'MBUYI', 'prenom' => 'Grace', 'sexe' => 'F', 'type_prise_en_charge' => 'prive']);
        $r = $this->demander('patient mbuyi');
        $this->assertSame(route('patients.show', $p), $r['liens'][0][1]);
        $r = $this->demander('dossier PAT-2026-777777');
        $this->assertStringContainsString('MBUYI', $r['liens'][0][0]);

        $r = $this->demander('stock de paracetamol');
        $this->assertSame('stock', $r['type']);
        $this->assertNotEmpty($r['lignes']);
        $this->assertSame('stock', $this->demander('produits périmés')['type']);
    }

    public function test_aide_au_diagnostic(): void
    {
        $r = $this->demander('fièvre, frissons et céphalées depuis 3 jours');
        $this->assertSame('diagnostic', $r['type']);
        $this->assertStringContainsString('Paludisme', $r['lignes'][0]);
        $this->assertStringContainsString('1F40', $r['lignes'][0]);

        $s = app(AideCliniqueService::class)->suggererDiagnostics('diarrhée aqueuse abondante, eau de riz, déshydratation');
        $this->assertSame('1A00', $s->first()['code']);
        $this->assertTrue($s->first()['alerte']);

        // Un seul signe banal ne suffit pas.
        $this->assertTrue(app(AideCliniqueService::class)->suggererDiagnostics('fièvre')->isEmpty());

        $this->postJson(route('assistant.diagnostics'), ['texte' => 'toux, fièvre, dyspnée et douleur thoracique'])
            ->assertOk()->assertJsonPath('suggestions.0.code', 'CA40');
    }

    public function test_controle_d_ordonnance_interactions_et_grossesse(): void
    {
        $etab = Establishment::value('id');
        $warfarine = Medicament::create(['establishment_id' => $etab, 'denomination_commune' => 'Warfarine', 'dosage' => '5mg', 'forme' => 'comprime', 'est_actif' => true]);
        $ibu = Medicament::create(['establishment_id' => $etab, 'denomination_commune' => 'Ibuprofène', 'dosage' => '400mg', 'forme' => 'comprime', 'est_actif' => true]);
        $p = Patient::create(['establishment_id' => $etab, 'dossier_number' => 'PAT-ORD-1', 'nom' => 'X', 'prenom' => 'Y', 'sexe' => 'F', 'type_prise_en_charge' => 'prive']);

        $alertes = app(AideCliniqueService::class)->controlerPrescription($p, [$warfarine->id, $ibu->id]);
        $this->assertContains('interaction', array_column($alertes, 'type'));

        Grossesse::create(['patient_id' => $p->id, 'establishment_id' => $etab, 'statut' => 'en_cours', 'date_dernieres_regles' => now()->subMonths(3)->toDateString(), 'user_id' => $this->admin->id]);
        $alertes = app(AideCliniqueService::class)->controlerPrescription($p, [$warfarine->id]);
        $this->assertContains('grossesse', array_column($alertes, 'type'));

        $this->assertSame([], app(AideCliniqueService::class)->controlerPrescription($p, []));
    }

    public function test_aucun_appel_reseau_dans_le_code_de_l_assistant(): void
    {
        foreach (['app/Services/AssistantService.php', 'app/Services/AideCliniqueService.php', 'app/Http/Controllers/AssistantController.php'] as $f) {
            $code = file_get_contents(base_path($f));
            $this->assertDoesNotMatchRegularExpression('/Http::|curl_|Guzzle|file_get_contents\(\s*[\'"]https?:|fsockopen|stream_socket_client/', $code, "{$f} ne doit faire aucun appel réseau.");
        }
        Http::assertNothingSent();
    }

    public function test_question_de_stock_posee_naturellement_et_forme_pour_enfant(): void
    {
        $etab = Establishment::value('id');
        $depot = \App\Models\Officine::where('type', 'depot_central')->firstOrFail();
        $cp = Medicament::create(['establishment_id' => $etab, 'denomination_commune' => 'Ibuprofène TEST', 'dosage' => '400 mg', 'forme' => 'comprime', 'est_actif' => true]);
        $service = app(\App\Services\GrandDepotService::class);
        $service->entrerEnStock($depot, $cp->id, 100, 'L1', null, 50, null, 'Init', 'Test');

        // Seulement des comprimés : non, mais les autres formes sont indiquées.
        $r = $this->demander('Y a t-il du ibuprofène TEST pour enfant?');
        $this->assertSame('stock', $r['type']);
        $this->assertStringStartsWith('Non', $r['texte']);
        $this->assertStringContainsString('Autres formes disponibles', implode(' ', $r['lignes']));

        // Un sirop en stock : oui.
        $sirop = Medicament::create(['establishment_id' => $etab, 'denomination_commune' => 'Ibuprofène TEST', 'dosage' => '100 mg/5 ml', 'forme' => 'sirop', 'est_actif' => true]);
        $service->entrerEnStock($depot, $sirop->id, 12, 'S1', null, 900, null, 'Init', 'Test');
        $r = $this->demander('Y a t-il du ibuprofène TEST pour enfant?');
        $this->assertStringStartsWith('Oui', $r['texte']);
        $this->assertStringContainsString('sirop', $r['lignes'][0]);
        $this->assertStringNotContainsString('400 mg', implode(' ', $r['lignes']));

        // Autres tournures, et l'article « de l' » devant une voyelle.
        $amox = Medicament::create(['establishment_id' => $etab, 'denomination_commune' => 'Amoxicilline TEST', 'dosage' => '500 mg', 'forme' => 'gelule', 'est_actif' => true]);
        $this->assertStringContainsString("de l'amoxicilline", $this->demander('Avez-vous de l amoxicilline TEST ?')['texte']);
        $this->assertStringStartsWith('Oui', $this->demander('Est-ce qu il reste du ibuprofene ?')['texte']);
    }
}
