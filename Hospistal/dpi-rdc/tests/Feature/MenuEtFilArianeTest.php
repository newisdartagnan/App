<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Menu;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RouteDef;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Le menu regroupé en rubriques, et le retour de chaque page vers sa
 * rubrique (fil d'Ariane).
 */
class MenuEtFilArianeTest extends TestCase
{
    use RefreshDatabase;

    /** Routes qui ne sont pas des pages : fichiers, JSON, fragments, outils tiers. */
    private const HORS_PAGES = [
        'dashboard', 'login', 'rubriques.show', 'api.*', 'horizon.*', 'telescope*', 'taches.fragment',
        'messagerie.fil', 'messagerie.non-lus', 'patients.recherche', 'patients.photo', 'compte.photo',
        'patients.empreintes.image', 'examens.pdf', 'examens.piece', 'maintenance.telecharger',
        'finance.depenses.piece', 'personnel.contrats.document', 'paie.bulletin.pdf', 'compte.bulletin.pdf', 'snis.csv', 'patients.carte', 'patients.carte-vaccination', 'hors-ligne',
        'livewire.*', 'sanctum.*', 'storage.*',
    ];

    /** @return array<int, RouteDef> */
    private function pages(): array
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RouteDef $r) => in_array('GET', $r->methods(), true) && $r->getName()
                && in_array('auth', $r->gatherMiddleware(), true)
                && ! \Illuminate\Support\Str::is(self::HORS_PAGES, $r->getName()))
            ->values()->all();
    }

    public function test_chaque_page_est_rattachee_a_une_rubrique(): void
    {
        $orphelines = collect($this->pages())
            ->reject(fn (RouteDef $r) => Menu::rattachement($r->getName()) !== null)
            ->map(fn (RouteDef $r) => $r->getName())->values()->all();

        $this->assertSame([], $orphelines, 'Pages sans rubrique : '.implode(', ', $orphelines));
    }

    public function test_chaque_page_affichee_ramene_a_sa_rubrique(): void
    {
        $this->seed();
        $admin = User::where('email', 'admin@dpi-rdc.local')->firstOrFail();
        $this->actingAs($admin);

        $verifiees = 0;
        $sansRetour = [];
        foreach ($this->pages() as $route) {
            $params = [];
            foreach ($route->signatureParameters(['subClass' => Model::class]) as $p) {
                $classe = $p->getType()?->getName();
                $modele = $classe ? $classe::query()->first() : null;
                if (! $modele) {
                    continue 2;
                }
                $params[$p->getName()] = $modele->getRouteKey();
            }
            preg_match_all('/\{(\w+)\??\}/', $route->uri(), $m);
            if (array_diff($m[1], array_keys($params)) !== []) {
                continue;
            }

            $reponse = $this->get(route($route->getName(), $params));
            $html = (string) $reponse->getContent();
            if ($reponse->getStatusCode() !== 200 || ! str_contains($html, 'dpi-nav')) {
                continue; // document imprimable, redirection
            }
            $verifiees++;
            $rubrique = Menu::rattachement($route->getName());
            if (! str_contains($html, 'fil-ariane') || ! str_contains($html, route('rubriques.show', $rubrique['cle']))) {
                $sansRetour[] = $route->getName();
            }
        }

        $this->assertGreaterThan(80, $verifiees, 'Trop peu de pages vérifiées.');
        $this->assertSame([], $sansRetour, 'Pages sans retour vers leur rubrique : '.implode(', ', $sansRetour));
    }

    public function test_le_menu_tient_en_huit_rubriques_et_garde_tous_les_liens(): void
    {
        $this->seed();
        $this->actingAs(User::where('email', 'admin@dpi-rdc.local')->firstOrFail());
        $html = $this->get(route('dashboard'))->assertOk()->getContent();

        preg_match('/<nav class="dpi-nav".*?<\/nav>/s', $html, $nav);
        $this->assertSame(7, substr_count($nav[0], 'nav-groupe'), 'Sept rubriques déroulantes attendues.');
        foreach (['patients.index', 'urgences.index', 'labo.index', 'grand-depot.tableau', 'finance.tableau', 'caisse.index',
            'rapports.index', 'snis.index', 'statistiques.index', 'parametres.index', 'utilisateurs.index', 'maintenance.index',
            'catalogue.services.index', 'taches.index', 'ambulances.index', 'recouvrement.index',
            'compta.tableau', 'compta.production', 'compta.creances', 'finance.budget', 'personnel.index', 'paie.index', 'compta.journal'] as $r) {
            $this->assertStringContainsString(route($r), $nav[0], "Lien perdu dans le menu : {$r}");
        }

        $this->get(route('rubriques.show', 'soins'))->assertOk()->assertSee('Laboratoire')->assertSee('← Accès rapides', false);
        $this->get(route('rubriques.show', 'inconnue'))->assertNotFound();
    }

    public function test_un_caissier_ne_voit_que_ses_rubriques(): void
    {
        $this->seed();
        $caissier = User::factory()->create(['establishment_id' => \App\Models\Establishment::value('id')]);
        $caissier->assignRole('caissier');
        $html = $this->actingAs($caissier)->get(route('dashboard'))->assertOk()->getContent();
        preg_match('/<nav class="dpi-nav".*?<\/nav>/s', $html, $nav);

        $this->assertStringContainsString('Caisse et finances', $nav[0]);
        $this->assertStringNotContainsString(route('maintenance.index'), $nav[0]);
        $this->assertStringNotContainsString(route('utilisateurs.index'), $nav[0]);
        $this->actingAs($caissier)->get(route('rubriques.show', 'administration'))->assertOk()->assertDontSee('Maintenance');
    }
}
