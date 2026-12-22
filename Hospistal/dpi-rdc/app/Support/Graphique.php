<?php

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * Un graphique, avant son dessin : un titre, des étiquettes, des séries.
 *
 * L'écran, le tableau « Voir les chiffres » et le fichier Excel lisent tous
 * cet objet. Ce qu'on exporte est donc toujours ce qu'on a sous les yeux.
 */
final class Graphique
{
    /** Au-delà, une liste ne se lit plus : la suite se regroupe. */
    private const BARRES_MAX = 10;

    /**
     * @param  list<array{court: string, long: string, partiel?: bool}>  $etiquettes
     * @param  list<array{nom: string, valeurs: list<int|float|null>, couleur: string, avant?: bool}>  $series
     * @param  array<string, mixed>  $plus  liens, notes, comparaison…
     */
    private function __construct(
        public readonly string $forme, public readonly string $titre, public readonly string $entete,
        public readonly array $etiquettes, public readonly array $series, public readonly string $unite = 'nombre', public readonly array $plus = [],
    ) {}

    // ── Les formes ─────────────────────────────────────────────────

    /**
     * Une valeur dans le temps : la période en couleur, celle d'avant en gris.
     *
     * @param  array{0: list<int|float|null>, 1: ?list<int|float|null>}  $valeurs
     */
    public static function courbe(string $titre, string $nom, PeriodeStatistique $p, array $valeurs, string $unite = 'nombre', array $plus = []): self
    {
        $points = $p->intervalles();
        $series = [['nom' => ucfirst($p->texte()), 'valeurs' => $valeurs[0], 'couleur' => 'var(--graph-1)']];
        if ($valeurs[1] !== null) {
            // Février face à janvier : les trois derniers jours de janvier restent tracés.
            $n = max(count($valeurs[0]), count($valeurs[1]));
            $points = array_pad($points, $n, ['court' => '', 'long' => 'Sans équivalent']);
            $series[0]['valeurs'] = array_pad($valeurs[0], $n, null);
            $series[] = ['nom' => ucfirst($p->texte(true)), 'valeurs' => array_pad($valeurs[1], $n, null), 'couleur' => 'var(--graph-avant)', 'avant' => true];
            $plus['avant'] = array_column($p->intervalles(true), 'long');
        }

        return new self('courbe', $titre, self::pas($p), $points, $series, $unite, ['mesure' => $nom] + $plus);
    }

    /** Deux mesures de même unité sur la même période. @param array<string, list<int|float|null>> $mesures */
    public static function courbes(string $titre, PeriodeStatistique $p, array $mesures, string $unite = 'nombre', array $plus = []): self
    {
        return new self('courbe', $titre, self::pas($p), $p->intervalles(), self::colorer($mesures), $unite, $plus);
    }

    /** Un total et ce qui le compose. @param array<string, list<int|float|null>> $parts */
    public static function colonnes(string $titre, PeriodeStatistique $p, array $parts, string $unite = 'nombre', array $plus = []): self
    {
        return new self('colonnes', $titre, self::pas($p), $p->intervalles(), self::colorer($parts), $unite, $plus);
    }

    /**
     * Une liste classée. Au-delà de dix, le reste se regroupe : le total reste juste.
     *
     * @param  Collection<int, object{cle: ?string, libelle: string, n: float, avant: float}>  $lignes
     * @param  array{lien?: callable, sans?: string, garderVide?: bool, sommable?: bool, part?: bool}  $plus
     */
    public static function barres(string $titre, string $entete, Collection $lignes, PeriodeStatistique $p, string $unite = 'nombre', array $plus = []): self
    {
        $sommable = $plus['sommable'] ?? true;
        $total = (float) $lignes->sum('n');
        $lignes = $lignes->filter(fn ($l) => $l->n != 0 || $l->avant != 0)->values();
        $sans = $sommable ? $lignes->firstWhere('cle', null) : null;
        if ($sans && ! ($plus['garderVide'] ?? false)) {
            // Une barre « non précisé » écrase les autres : elle se dit en note.
            $lignes = $lignes->reject(fn ($l) => $l->cle === null)->values();
            $plus['note'] = $sans->n > 0 ? Montant::nombre($sans->n).' '.($plus['sans'] ?? 'sans '.mb_strtolower($entete).' indiqué').'.' : null;
        }
        if ($lignes->count() > self::BARRES_MAX + 1) {
            $suite = $lignes->slice(self::BARRES_MAX);
            $lignes = $lignes->take(self::BARRES_MAX);
            if ($sommable) {
                $lignes->push((object) ['cle' => false, 'libelle' => 'Autres ('.$suite->count().')', 'n' => $suite->sum('n'), 'avant' => $suite->sum('avant')]);
            }
        }
        $lien = $plus['lien'] ?? null;

        return new self('barres', $titre, $entete, $lignes->map(fn ($l) => ['court' => $l->libelle, 'long' => $l->libelle])->all(), array_values(array_filter([
            ['nom' => ucfirst($p->texte()), 'valeurs' => $lignes->pluck('n')->all(), 'couleur' => 'var(--graph-1)'],
            $p->compare() ? ['nom' => ucfirst($p->texte(true)), 'valeurs' => $lignes->pluck('avant')->all(), 'couleur' => 'var(--graph-avant)', 'avant' => true] : null,
        ])), $unite, ['liens' => $lignes->map(fn ($l) => $lien && is_string($l->cle) && $l->n > 0 ? $lien($l->cle) : null)->all(), 'total' => $sommable && ($plus['part'] ?? true) ? $total : null] + $plus);
    }

    /**
     * Une grille où la couleur dit la quantité.
     *
     * @param  list<string>  $colonnes
     * @param  array<string, list<int|float|null>>  $lignes
     * @param  array{paliers?: list<float>, bulles?: array, liens?: array, colonnesLongues?: list<string>}  $plus
     */
    public static function carte(string $titre, string $entete, array $colonnes, array $lignes, string $unite = 'nombre', array $plus = []): self
    {
        return new self('carte', $titre, $entete, array_map(fn ($c, $i) => ['court' => $c, 'long' => $plus['colonnesLongues'][$i] ?? $c], $colonnes, array_keys($colonnes)),
            array_map(fn ($nom, $v) => ['nom' => $nom, 'valeurs' => $v, 'couleur' => ''], array_keys($lignes), $lignes), $unite, $plus);
    }

    /** Femmes à gauche, hommes à droite, les plus âgés en haut. @param array<string, array<string, int>> $tranches */
    public static function pyramide(string $titre, array $tranches, array $plus = []): self
    {
        $tranches = array_reverse($tranches, true);
        $sans = array_sum(array_column($tranches, 'autre'));

        return new self('pyramide', $titre, 'Tranche d\'âge', array_map(fn ($t) => ['court' => $t, 'long' => $t], array_keys($tranches)), [
            ['nom' => 'Femmes', 'cle' => 'F', 'valeurs' => array_column($tranches, 'F'), 'couleur' => 'var(--graph-2)'],
            ['nom' => 'Hommes', 'cle' => 'M', 'valeurs' => array_column($tranches, 'M'), 'couleur' => 'var(--graph-1)'],
        ], 'nombre', ['cles' => array_keys($tranches), 'note' => $sans > 0 ? "{$sans} de sexe non précisé." : null] + $plus);
    }

    /** Un taux par ligne, chacun contre son propre plafond. @param array<string, array{0: int, 1: int, 2?: ?string}> $lignes nom => [occupés, places, lien] */
    public static function jauges(string $titre, string $entete, array $lignes, string $plein, string $places, array $plus = []): self
    {
        return new self('jauges', $titre, $entete, array_map(fn ($n) => ['court' => $n, 'long' => $n], array_keys($lignes)), [
            ['nom' => $plein, 'valeurs' => array_column($lignes, 0), 'couleur' => 'var(--graph-1)'], ['nom' => $places, 'valeurs' => array_column($lignes, 1), 'couleur' => ''],
        ], 'nombre', ['liens' => array_map(fn ($l) => $l[2] ?? null, array_values($lignes))] + $plus);
    }

    // ── Ce que le dessin demande ────────────────────────────────────────

    public function vide(): bool
    {
        return $this->etiquettes === [] || $this->forme !== 'jauges' && collect($this->series)->every(fn ($s) => collect($s['valeurs'])->every(fn ($v) => (float) $v === 0.0));
    }

    /**
     * Le haut de l'axe et ses repères, en nombres ronds.
     *
     * @return array{max: float, reperes: list<float>}
     */
    public function echelle(): array
    {
        $haut = $this->forme === 'colonnes' ? max([0, ...$this->totaux()]) : max([0, ...array_map(fn ($s) => max([0, ...array_map('floatval', $s['valeurs'])]), $this->series)]);
        $haut = max($haut, (float) ($this->plus['repere'][1] ?? 0));
        $pas = self::rond($haut / 4);
        // On ne compte pas des quarts de patients.
        $pas = $this->unite === 'nombre' ? max(1, ceil($pas)) : $pas;
        $n = max(1, (int) ceil($haut / $pas - 1e-9));

        return ['max' => $n * $pas, 'reperes' => array_map(fn ($i) => $i * $pas, range(0, $n))];
    }

    /** @return list<float> la hauteur de chaque colonne */
    public function totaux(): array
    {
        return array_map(fn ($i) => array_sum(array_map(fn ($s) => max(0, (float) $s['valeurs'][$i]), $this->series)), array_keys($this->etiquettes));
    }

    /**
     * Les morceaux d'une ligne : un point sans valeur la coupe.
     *
     * @return list<list<array{0: float, 1: float}>>
     */
    public function traces(array $valeurs, float $max): array
    {
        $morceaux = [[]];
        foreach ($valeurs as $i => $v) {
            $v === null ? $morceaux[] = [] : $morceaux[array_key_last($morceaux)][] = [$i + 0.5, round(100 - max(0, $v) / $max * 100, 2)];
        }

        return array_values(array_filter($morceaux));
    }

    /** Une étiquette sur trois, sur cinq… pour que l'axe reste lisible. */
    public function pasEtiquettes(int $places): int
    {
        return max(1, (int) ceil(count($this->etiquettes) / $places));
    }

    public function ecrire(mixed $v, bool $court = false): string
    {
        // Une durée moyenne nulle : personne n'est sorti, il n'y a rien à dire.
        return $v === null || ($this->unite === 'jours' && (float) $v === 0.0) ? '—' : match ($this->unite) {
            'fc' => $court ? Montant::court($v) : Montant::fc($v),
            'pourcent' => Montant::pourcent($v),
            'jours' => str_replace('.', ',', (string) round((float) $v, 1))."\u{00A0}j",
            'moyenne' => str_replace('.', ',', (string) round((float) $v, 1)),
            default => $court && $v >= 10000 ? Montant::court($v) : Montant::nombre($v, fmod((float) $v, 1.0) === 0.0 ? 0 : 1),
        };
    }

    /**
     * Ce que dit la bulle d'un point : la valeur d'abord, son nom ensuite.
     *
     * @return array{t: string, l: list<array{0: string, 1: string, 2: string}>, u?: string, a?: string}
     */
    public function bulle(int $i): array
    {
        $e = $this->etiquettes[$i];
        $lignes = [];
        foreach ($this->series as $s) {
            if (($s['valeurs'][$i] ?? null) !== null) {
                $nom = match (true) {
                    ($s['avant'] ?? false) && $this->forme === 'courbe' => $this->plus['avant'][$i] ?? '',
                    $this->forme === 'courbe' && isset($this->plus['mesure']) => $this->plus['mesure'],
                    $s['avant'] ?? false => 'avant', $this->forme === 'barres' => 'sur la période', default => $s['nom'],
                };
                $lignes[] = [$s['couleur'], $this->ecrire($s['valeurs'][$i]), $nom];
            }
        }
        if ($this->forme === 'colonnes') {
            $lignes = [...array_reverse($lignes), ['', $this->ecrire($this->totaux()[$i]), 'au total']];
        }
        if ($this->forme === 'barres' && ($this->plus['total'] ?? 0) > 0) {
            $lignes[] = ['', Montant::pourcent($this->series[0]['valeurs'][$i] / $this->plus['total'] * 100), 'du total'];
        }
        if (isset($this->plus['repere'])) {
            $lignes[] = ['', $this->ecrire($this->plus['repere'][1]), mb_strtolower($this->plus['repere'][0])];
        }
        if (($e['partiel'] ?? false) && $this->forme !== 'barres') {
            $lignes[] = ['', 'incomplet', 'le chiffre va encore monter'];
        }

        return ['t' => ucfirst($e['long']), 'l' => $lignes] + $this->suite($this->plus['liens'][$i] ?? null);
    }

    /** La bulle d'une case de grille. */
    public function bulleCase(int $ligne, int $colonne): array
    {
        $s = $this->series[$ligne];

        return ['t' => $s['nom'].', '.$this->etiquettes[$colonne]['long'], 'l' => $this->plus['bulles'][$ligne][$colonne] ?? [['', $this->ecrire($s['valeurs'][$colonne]), '']]]
            + $this->suite($this->plus['liens'][$ligne][$colonne] ?? null);
    }

    public function bullePyramide(int $serie, int $i): array
    {
        $s = $this->series[$serie];
        $total = array_sum(array_map(fn ($x) => array_sum($x['valeurs']), $this->series));
        $lien = $this->plus['lien'] ?? null;

        return ['t' => $s['nom'].', '.$this->etiquettes[$i]['long'], 'l' => [[$s['couleur'], $this->ecrire($s['valeurs'][$i]), 'passages'], ['', Montant::pourcent($s['valeurs'][$i] / max(1, $total) * 100), 'du total']]]
            + $this->suite($lien && $s['valeurs'][$i] > 0 ? $lien($this->plus['cles'][$i], $s['cle']) : null);
    }

    /** La bulle en une phrase, pour qui écoute la page. */
    public static function phrase(array $bulle): string
    {
        return $bulle['t'].' : '.implode(', ', array_map(fn ($l) => trim($l[1].' '.$l[2]), $bulle['l']));
    }

    /** De 0 (rien) à 5 (le plus foncé). */
    public function niveau(int|float|null $v): int
    {
        if ($v === null || $v <= 0) {
            return 0;
        }
        foreach ($this->paliers() as $n => $seuil) {
            if ($v < $seuil) {
                return $n + 1;
            }
        }

        return 5;
    }

    /** @return list<float> les quatre seuils entre les cinq teintes */
    public function paliers(): array
    {
        if (isset($this->plus['paliers'])) {
            return $this->plus['paliers'];
        }
        $max = max([0.0001, ...array_map(fn ($s) => max([0, ...array_map('floatval', $s['valeurs'])]), $this->series)]);

        return array_map(fn ($i) => self::rond($max / 5) * $i, [1, 2, 3, 4]);
    }

    /**
     * Les mêmes chiffres, en lignes et colonnes.
     *
     * @return array{colonnes: list<string>, lignes: list<list<string|int|float|null>>}
     */
    public function tableau(): array
    {
        if ($this->forme === 'carte') {
            return ['colonnes' => [$this->entete, ...array_map(fn ($e) => $e['court'].($this->plus['uniteColonnes'] ?? ''), $this->etiquettes)],
                'lignes' => array_map(fn ($s) => [$s['nom'], ...$s['valeurs']], $this->series)];
        }

        $mesure = $this->plus['mesure'] ?? null;
        $colonnes = [$this->entete];
        foreach ($this->series as $s) {
            if (($s['avant'] ?? false) && $this->forme === 'courbe') {
                $colonnes[] = 'Comparé à';
            }
            $colonnes[] = $mesure ? $mesure.(($s['avant'] ?? false) ? ' (avant)' : '') : $s['nom'];
        }
        if ($this->forme === 'colonnes') {
            $colonnes[] = 'Total';
        }
        $totaux = $this->forme === 'colonnes' ? $this->totaux() : [];

        return ['colonnes' => $colonnes, 'lignes' => array_map(function ($i) use ($totaux) {
            $ligne = [ucfirst($this->etiquettes[$i]['long'])];
            foreach ($this->series as $s) {
                if (($s['avant'] ?? false) && $this->forme === 'courbe') {
                    $ligne[] = $this->plus['avant'][$i] ?? '';
                }
                $ligne[] = $s['valeurs'][$i];
            }

            return [...$ligne, ...($totaux ? [$totaux[$i]] : [])];
        }, array_keys($this->etiquettes))];
    }

    // ── Outils ──────────────────────────────────────────────────────────

    /** Le premier « nombre rond » au-dessus : 1, 2, 2,5, 5, 10 et leurs dizaines. */
    private static function rond(float $n): float
    {
        $n = max($n, 0.0001);
        $dix = 10 ** floor(log10($n));

        return collect([1, 2, 2.5, 5, 10])->map(fn ($m) => $m * $dix)->first(fn ($m) => $m >= $n - 1e-9);
    }

    /** Une couleur appartient à une série, pas à son rang : l'ordre donné fait foi. */
    private static function colorer(array $mesures): array
    {
        $i = 0;

        return array_map(function ($nom, $v) use (&$i) {
            $i++;

            return ['nom' => $nom, 'valeurs' => $v, 'couleur' => $i <= 3 ? "var(--graph-{$i})" : 'var(--graph-avant)'];
        }, array_keys($mesures), $mesures);
    }

    private static function pas(PeriodeStatistique $p): string
    {
        return ['heure' => 'Heure', 'jour' => 'Jour', 'semaine' => 'Semaine', 'mois' => 'Mois'][$p->pas];
    }

    private function suite(?string $lien): array
    {
        return $lien ? ['u' => $lien, 'a' => $this->plus['action'] ?? 'Voir les dossiers'] : [];
    }
}
