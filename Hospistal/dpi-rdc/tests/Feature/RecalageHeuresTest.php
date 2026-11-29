<?php

namespace Tests\Feature;

use App\Models\Establishment;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Le recalage unique des heures enregistrées en UTC avant le passage à l'heure locale. */
class RecalageHeuresTest extends TestCase
{
    use RefreshDatabase;

    public function test_simulation_puis_recalage_une_seule_fois(): void
    {
        $this->seed();
        $this->actingAs(User::where('email', 'admin@dpi-rdc.local')->firstOrFail());
        $p = Patient::create(['establishment_id' => Establishment::value('id'), 'dossier_number' => 'PAT-TZ-1',
            'nom' => 'HEURE', 'prenom' => 'Test', 'sexe' => 'M', 'type_prise_en_charge' => 'prive']);
        DB::table('patients')->where('id', $p->id)->update(['created_at' => '2026-11-01 08:00:00']);

        $this->artisan('dpi:recaler-heures')->expectsOutputToContain('Simulation')->assertSuccessful();
        $this->assertSame('2026-11-01 08:00:00', DB::table('patients')->where('id', $p->id)->value('created_at'));

        $this->artisan('dpi:recaler-heures', ['--appliquer' => true])->expectsOutputToContain('Recalage terminé')->assertSuccessful();
        $this->assertSame('2026-11-01 09:00:00', DB::table('patients')->where('id', $p->id)->value('created_at'));

        // Jamais deux fois.
        $this->artisan('dpi:recaler-heures', ['--appliquer' => true])->expectsOutputToContain('déjà été fait')->assertSuccessful();
        $this->assertSame('2026-11-01 09:00:00', DB::table('patients')->where('id', $p->id)->value('created_at'));
    }
}
