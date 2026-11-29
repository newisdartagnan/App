<?php

namespace App\Console\Commands;

use App\Services\ParametreService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Recale une fois pour toutes les heures enregistrées en UTC.
 *
 * Jusqu'au passage à l'heure locale, l'application écrivait ses dates en
 * temps universel : à Kinshasa, tout affichait une heure de retard. Cette
 * commande ajoute le décalage du fuseau (APP_TIMEZONE) à chaque colonne
 * horodatée, en une transaction, et se note comme faite pour ne jamais
 * s'appliquer deux fois. Sans --appliquer, elle ne fait que compter.
 *
 * Le journal d'audit n'est pas touché : il est inviolable par construction.
 * Les colonnes « date » seules (date de naissance, d'un acte) ne changent pas.
 */
class RecalerHeures extends Command
{
    protected $signature = 'dpi:recaler-heures {--appliquer : Exécuter réellement le recalage}';

    protected $description = 'Ajoute le décalage du fuseau local aux heures enregistrées en UTC avant le passage à l\'heure de Kinshasa';

    public const CLE = 'heures_recalees_fuseau';

    public const TABLES_EXCLUES = [
        'migrations', 'audit_logs', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches',
        'failed_jobs', 'password_reset_tokens', 'personal_access_tokens',
    ];

    public function handle(ParametreService $parametres): int
    {
        if ($deja = $parametres->lire(self::CLE)) {
            $this->warn('Le recalage a déjà été fait le '.($deja['le'] ?? '?').' : rien à faire.');

            return self::SUCCESS;
        }

        $fuseau = new \DateTimeZone(config('app.timezone'));
        $secondes = $fuseau->getOffset(new \DateTime('now', new \DateTimeZone('UTC')));
        if ($secondes === 0) {
            $this->info('Le fuseau de l\'application est UTC : aucun décalage à appliquer.');

            return self::SUCCESS;
        }

        $colonnes = collect(DB::select("
            select table_name, column_name
            from information_schema.columns
            where table_schema = current_schema()
              and data_type = 'timestamp without time zone'
            order by table_name, column_name
        "))->reject(fn ($c) => in_array($c->table_name, self::TABLES_EXCLUES, true) || str_starts_with($c->table_name, 'telescope_'));

        $intervalle = ($secondes > 0 ? '+' : '-').abs($secondes).' seconds';
        $this->info(sprintf('Fuseau %s : décalage de %s heure(s) sur %d colonnes.', $fuseau->getName(), $secondes / 3600, $colonnes->count()));

        $total = 0;
        foreach ($colonnes as $c) {
            $n = DB::table($c->table_name)->whereNotNull($c->column_name)->count();
            $total += $n;
            if ($n > 0) {
                $this->line(sprintf('  %-40s %-28s %d', $c->table_name, $c->column_name, $n));
            }
        }

        if (! $this->option('appliquer')) {
            $this->warn("Simulation : {$total} valeurs seraient recalées. Faites d'abord une sauvegarde, puis relancez avec --appliquer.");

            return self::SUCCESS;
        }

        DB::transaction(function () use ($colonnes, $intervalle, $parametres, $total) {
            foreach ($colonnes as $c) {
                DB::statement(sprintf(
                    'UPDATE "%s" SET "%s" = "%s" + interval \'%s\' WHERE "%s" IS NOT NULL',
                    $c->table_name, $c->column_name, $c->column_name, $intervalle, $c->column_name
                ));
            }
            $parametres->ecrire(self::CLE, ['le' => now()->format('d/m/Y H:i'), 'valeurs' => $total, 'fuseau' => config('app.timezone')]);
        });

        $this->info("Recalage terminé : {$total} valeurs avancées à l'heure locale.");

        return self::SUCCESS;
    }
}
