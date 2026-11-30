<?php

namespace Tests\Feature;

use App\Models\Facture;
use App\Models\User;
use App\Models\Visit;
use App\Services\ParametreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Tenue en charge : les écrans ne doivent pas ralentir à mesure que
 * l'hôpital accumule des données.
 *
 * Le piège classique est la requête par ligne (« N+1 ») : invisible avec
 * dix patients, elle fige la page avec cent mille. On remplit donc la base
 * avec le générateur de volume, puis on vérifie que le nombre de requêtes de
 * chaque écran lourd reste borné, quel que soit le nombre de lignes.
 */
class TenueEnChargeTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->admin = User::where('email', 'admin@dpi-rdc.local')->firstOrFail();
        $this->actingAs($this->admin);
    }

    private function remplir(int $patients): void
    {
        $this->artisan('dpi:generer-volume', ['--patients' => $patients, '--visites' => 2, '--jours' => 1, '--force' => true])
            ->assertSuccessful();
    }

    /** Nombre de requêtes SQL lancées pour afficher une page. */
    private function requetes(string $url): int
    {
        $n = 0;
        DB::listen(function () use (&$n) {
            $n++;
        });
        $this->get($url)->assertOk();

        return $n;
    }

    public function test_le_generateur_remplit_toutes_les_tables_liees(): void
    {
        $this->remplir(30);

        $this->assertSame(60, Visit::whereHas('patient', fn ($q) => $q->where('dossier_number', 'like', 'V%'))->count());
        $this->assertSame(60, Facture::where('numero_facture', 'like', 'FV%')->count());
        $this->assertGreaterThan(0, DB::table('prescriptions')->whereNotNull('consultation_id')->count());
        $this->assertSame(120, DB::table('lignes_facture')->join('factures', 'factures.id', '=', 'lignes_facture.facture_id')
            ->where('numero_facture', 'like', 'FV%')->count());
    }

    public function test_le_generateur_refuse_la_production(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('dpi:generer-volume', ['--force' => true])->assertFailed();
    }

    public function test_les_pages_lourdes_ne_font_pas_une_requete_par_ligne(): void
    {
        $pages = [
            route('caisse.index'), route('pharmacie.prescriptions'), route('parcours.attente'),
            route('parcours.moi'), route('recouvrement.index'), route('snis.index'),
            route('dashboard'), route('patients.index'), route('consultations.index'),
            route('urgences.index'), route('statistiques.index'), route('recherche', ['q' => 'kab']),
        ];

        $this->remplir(10);
        $peu = array_map(fn ($u) => $this->requetes($u), $pages);

        $this->remplir(60);
        $beaucoup = array_map(fn ($u) => $this->requetes($u), $pages);

        foreach ($pages as $i => $url) {
            // Six fois plus de données, et pas plus de requêtes (à quelques
            // lectures près : cache, pagination).
            $this->assertLessThanOrEqual($peu[$i] + 3, $beaucoup[$i],
                "{$url} : {$peu[$i]} requêtes avec peu de données, {$beaucoup[$i]} avec six fois plus.");
        }
    }

    public function test_la_caisse_pagine_et_filtre_les_impayes(): void
    {
        $this->remplir(60);
        Facture::where('numero_facture', 'like', 'FV%')->update(['statut' => 'emise']);

        $page = $this->get(route('caisse.index'))->assertOk();
        $this->assertCount(50, $page->viewData('facturesEnAttente')->items());
        $page->assertSee('facture(s) en attente');

        $une = Facture::where('numero_facture', 'like', 'FV%')->orderBy('numero_facture')->first();
        $filtre = $this->get(route('caisse.index', ['q' => $une->numero_facture]))->assertOk();
        $this->assertSame(1, $filtre->viewData('facturesEnAttente')->total());
    }

    public function test_les_chiffres_du_jour_comptent_les_passages_du_jour(): void
    {
        $this->remplir(5);
        $page = $this->get(route('dashboard'))->assertOk();

        $this->assertSame(Visit::whereBetween('date_entree', [today(), today()->endOfDay()])->count(), $page->viewData('stats')['admissions']);
    }

    public function test_un_reglage_jamais_saisi_ne_relance_pas_de_requete(): void
    {
        Cache::flush();
        $parametres = app(ParametreService::class);
        $parametres->lire('reglage_inexistant', 'defaut');

        $n = 0;
        DB::listen(function ($q) use (&$n) {
            if (str_contains($q->sql, 'parametres')) {
                $n++;
            }
        });

        $this->assertSame('defaut', $parametres->lire('reglage_inexistant', 'defaut'));
        $this->assertSame(0, $n);
    }
}
