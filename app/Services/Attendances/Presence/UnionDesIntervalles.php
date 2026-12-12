<?php

declare(strict_types=1);

namespace App\Services\Attendances\Presence;

use Carbon\CarbonInterface;

/**
 * #1885 — le temps passé dans une fenêtre : l'UNION des intervalles de connexion, coupés à la fenêtre.
 *
 * Union et non somme : deux onglets ouverts en même temps ne comptent qu'une fois. Un intervalle encore ouvert
 * (sortie nulle) court jusqu'à la fin de la fenêtre. Fonction pure, sans base ni horloge.
 */
final class UnionDesIntervalles
{
    /** @param  list<array{0: CarbonInterface, 1: CarbonInterface|null}>  $intervalles */
    public static function secondes(array $intervalles, CarbonInterface $debut, CarbonInterface $fin): int
    {
        $coupes = [];
        foreach ($intervalles as [$entree, $sortie]) {
            $de = max($entree->getTimestamp(), $debut->getTimestamp());
            $a = min(($sortie ?? $fin)->getTimestamp(), $fin->getTimestamp());
            if ($a > $de) {
                $coupes[] = [$de, $a];
            }
        }
        usort($coupes, static fn (array $x, array $y): int => $x[0] <=> $y[0]);

        $total = 0;
        $courant = null;
        foreach ($coupes as [$de, $a]) {
            if ($courant !== null && $de <= $courant[1]) {
                $courant[1] = max($courant[1], $a);

                continue;
            }
            $total += $courant === null ? 0 : $courant[1] - $courant[0];
            $courant = [$de, $a];
        }

        return $total + ($courant === null ? 0 : $courant[1] - $courant[0]);
    }
}
