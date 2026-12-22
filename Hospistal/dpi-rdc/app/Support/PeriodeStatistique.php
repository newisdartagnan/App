<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * La période qu'on regarde, celle à laquelle on la compare, et le pas des
 * courbes : l'heure pour un jour, puis le jour, la semaine et le mois.
 *
 * Tous les écrans de statistiques partent d'ici. Deux graphiques d'une même
 * page ne peuvent donc pas parler de jours différents.
 */
final class PeriodeStatistique
{
    public const COMPARAISONS = ['precedente' => 'La période d\'avant', 'annee' => 'La même, un an plus tôt', 'aucune' => 'Rien'];

    /** Dix ans : au-delà, c'est une faute de frappe dans l'année. */
    private const JOURS_MAX = 3660;

    public readonly CarbonImmutable $du;

    public readonly CarbonImmutable $au;

    public readonly ?CarbonImmutable $avantDu;

    public readonly ?CarbonImmutable $avantAu;

    public readonly string $pas;

    public function __construct(string $du, string $au, public readonly string $comparaison = 'precedente')
    {
        [$a, $b] = [CarbonImmutable::parse($du)->startOfDay(), CarbonImmutable::parse($au)->startOfDay()];
        [$a, $b] = $a->greaterThan($b) ? [$b, $a] : [$a, $b];
        // « Jusqu'au 31 » le 22 : on s'arrête à aujourd'hui, sans quoi vingt-deux
        // jours vécus se compareraient à un mois entier.
        $b = $a->isPast() ? $b->min(CarbonImmutable::today()) : $b;
        $this->du = $a->diffInDays($b) > self::JOURS_MAX ? $b->subDays(self::JOURS_MAX) : $a;
        $this->au = $b;

        $jours = $this->jours();
        $this->pas = match (true) {
            $jours === 1 => 'heure', $jours <= 62 => 'jour', $jours <= 184 => 'semaine', default => 'mois',
        };
        [$this->avantDu, $this->avantAu] = $this->avant();
    }

    /** Une date illisible ne casse pas la page : elle rend le mois en cours. */
    public static function depuisRequete(Request $request): self
    {
        $lire = fn (string $cle, string $defaut) => is_string($v = $request->query($cle)) && preg_match('/^(19|20)\d{2}-\d{2}-\d{2}$/', $v)
            && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? $v : $defaut;
        $comparaison = $request->query('comparer');

        return new self(
            $lire('debut', now()->startOfMonth()->toDateString()), $lire('fin', now()->toDateString()),
            is_string($comparaison) && isset(self::COMPARAISONS[$comparaison]) ? $comparaison : 'precedente',
        );
    }

    public function jours(): int
    {
        return (int) $this->du->diffInDays($this->au) + 1;
    }

    public function compare(): bool
    {
        return $this->avantDu !== null;
    }

    /**
     * Une journée en cours se compare à la même heure la veille : à midi, elle
     * paraîtrait sinon deux fois plus creuse. $entier rend la journée complète,
     * pour tracer sa courbe jusqu'au soir.
     *
     * @return array{0: string, 1: string}
     */
    public function bornes(bool $avant = false, bool $entier = false): array
    {
        [$du, $au] = $avant ? [$this->avantDu, $this->avantAu] : [$this->du, $this->au];

        return [$du->toDateString().' 00:00:00', $au->toDateString().' '.($avant && ! $entier && $this->memeHeure() ? now()->format('H:i:s') : '23:59:59').'.999'];
    }

    /** On regarde la journée en cours. */
    public function memeHeure(): bool
    {
        return $this->pas === 'heure' && $this->du->isToday();
    }

    /** « comparé … au 21 décembre à la même heure », « … à la période du 1er au 22 novembre » */
    public function contre(): string
    {
        $avant = $this->texte(true);

        return $this->pas === 'heure' ? 'au '.substr($avant, 3).($this->memeHeure() ? ', à la même heure' : '') : 'à la période '.$avant;
    }

    public function texte(bool $avant = false): string
    {
        return $avant ? self::enMots($this->avantDu, $this->avantAu) : self::enMots($this->du, $this->au);
    }

    /** L'adresse de la page, pour garder la période en changeant d'écran. */
    public function parametres(): array
    {
        return ['debut' => $this->du->toDateString(), 'fin' => $this->au->toDateString()]
            + ($this->comparaison === 'precedente' ? [] : ['comparer' => $this->comparaison]);
    }

    /**
     * Le rang de l'intervalle où tombe une date, en SQL. Les bornes viennent
     * de dates relues par Carbon, jamais du texte reçu.
     */
    public function rang(string $colonne, bool $avant = false): string
    {
        $base = $avant ? $this->avantDu : $this->du;

        return match ($this->pas) {
            'heure' => "EXTRACT(HOUR FROM {$colonne})::int",
            'jour' => "({$colonne}::date - DATE '{$base->toDateString()}')",
            'semaine' => "(({$colonne}::date - DATE '{$base->toDateString()}') / 7)",
            'mois' => "(EXTRACT(YEAR FROM {$colonne}) * 12 + EXTRACT(MONTH FROM {$colonne}) - ".($base->year * 12 + $base->month).')::int',
        };
    }

    /**
     * Les points de la courbe. « Partiel » : la journée, la semaine ou le mois
     * n'est pas fini, son chiffre va encore monter.
     *
     * @return list<array{debut: CarbonImmutable, fin: CarbonImmutable, court: string, long: string, futur: bool, partiel: bool}>
     */
    public function intervalles(bool $avant = false): array
    {
        [$du, $au] = $avant ? [$this->avantDu, $this->avantAu] : [$this->du, $this->au];
        $points = [];

        if ($this->pas === 'heure') {
            for ($h = 0; $h < 24; $h++) {
                $t = $du->addHours($h);
                $points[] = ['debut' => $du, 'fin' => $du, 'court' => $h.' h', 'long' => self::jour($du)." de {$h} h à ".($h + 1).' h',
                    'futur' => $t->isFuture(), 'partiel' => $t->isCurrentHour()];
            }

            return $points;
        }

        $unMois = $du->isSameMonth($au);
        for ($a = $du; $a->lessThanOrEqualTo($au); $a = $b->addDay()) {
            $b = match ($this->pas) {
                'jour' => $a, 'semaine' => $a->addDays(6), 'mois' => $a->endOfMonth()->startOfDay(),
            };
            $plein = $b->lessThanOrEqualTo($au) && ($this->pas !== 'mois' || $a->day === 1);
            $b = $b->min($au)->startOfDay();
            $points[] = [
                'debut' => $a, 'fin' => $b,
                'court' => match ($this->pas) {
                    'jour' => $unMois ? (string) $a->day : $a->format('d/m'), 'semaine' => $a->format('d/m'),
                    'mois' => $a->locale('fr')->isoFormat('MMM').($a->month === 1 || $points === [] ? ' '.$a->format('y') : ''),
                },
                'long' => match (true) {
                    $this->pas === 'jour' => self::jour($a), $this->pas === 'mois' && $plein => $a->locale('fr')->isoFormat('MMMM YYYY'),
                    default => self::enMots($a, $b),
                },
                'futur' => $a->isFuture(), 'partiel' => ! $a->isFuture() && (! $plein || ! $b->isPast() || $b->isToday()),
            ];
        }

        return $points;
    }

    /** « du 1er au 22 décembre 2026 » */
    public static function enMots(CarbonImmutable $du, CarbonImmutable $au): string
    {
        $jour = fn (CarbonImmutable $d) => $d->day === 1 ? '1er' : (string) $d->day;
        $mois = fn (CarbonImmutable $d) => ' '.$d->locale('fr')->isoFormat('MMMM');

        return match (true) {
            $du->isSameDay($au) => 'le '.$jour($du).$mois($du).' '.$du->year,
            $du->isSameMonth($au) => 'du '.$jour($du).' au '.$jour($au).$mois($au).' '.$au->year,
            $du->year === $au->year => 'du '.$jour($du).$mois($du).' au '.$jour($au).$mois($au).' '.$au->year,
            default => 'du '.$jour($du).$mois($du).' '.$du->year.' au '.$jour($au).$mois($au).' '.$au->year,
        };
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function raccourcis(): array
    {
        $j = CarbonImmutable::today();
        $dernier = $j->startOfMonth()->subMonth();

        return array_map(fn ($b) => [$b[0]->toDateString(), $b[1]->toDateString()], [
            'Aujourd\'hui' => [$j, $j], '7 jours' => [$j->subDays(6), $j], '30 jours' => [$j->subDays(29), $j],
            'Ce mois' => [$j->startOfMonth(), $j], 'Mois dernier' => [$dernier, $dernier->endOfMonth()],
            '3 mois' => [$j->subMonthsNoOverflow(3)->addDay(), $j],
            'Cette année' => [$j->startOfYear(), $j], 'Année dernière' => [$j->subYear()->startOfYear(), $j->subYear()->endOfYear()],
        ]);
    }

    private static function jour(CarbonImmutable $d): string
    {
        return $d->locale('fr')->isoFormat($d->day === 1 ? 'dddd [1er] MMMM YYYY' : 'dddd D MMMM YYYY');
    }

    /**
     * Du 1er au 22 décembre se compare au 1er au 22 novembre, pas aux
     * vingt-deux jours précédents : une fin de mois ne vaut pas un début.
     * Pour le reste, on prend le même nombre de jours juste avant.
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    private function avant(): array
    {
        if ($this->comparaison === 'aucune') {
            return [null, null];
        }
        if ($this->comparaison === 'annee') {
            return [$this->du->subYearNoOverflow(), $this->finDeMois() && $this->du->day === 1
                ? $this->au->startOfMonth()->subYear()->endOfMonth()->startOfDay() : $this->au->subYearNoOverflow()];
        }
        if ($this->du->day !== 1 || $this->jours() === 1) {
            return [$this->du->subDays($this->jours()), $this->du->subDay()];
        }

        $mois = ($this->au->year - $this->du->year) * 12 + $this->au->month - $this->du->month + 1;

        return [$this->du->subMonths($mois), $this->finDeMois()
            ? $this->au->startOfMonth()->subMonths($mois)->endOfMonth()->startOfDay() : $this->au->subMonthsNoOverflow($mois)];
    }

    private function finDeMois(): bool
    {
        return $this->au->isLastOfMonth();
    }
}
