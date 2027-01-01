<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use Carbon\CarbonInterface;

/**
 * frontend_lms#913 (F2, décision P2 du user) : la charge par semaine, CALCULÉE depuis les séances planifiées.
 *
 * - Une semaine planifiée : une semaine de la plage qui a au moins une séance non facultative. Une semaine vide
 *   (congés) n'abaisse pas la charge.
 * - `seances_minutes` : la MÉDIANE, sur les semaines planifiées, de la durée des séances non facultatives.
 * - `facultatives_minutes` : la même médiane, à part, pour les séances facultatives.
 * - `evaluations` : le plus petit et le plus grand nombre d'évaluations d'une semaine planifiée.
 * - `estimee` : vrai dès qu'une séance comptée n'a pas de fin connue, sa durée supposée de 2 h
 *   ({@see SeanceDuProgramme}).
 *
 * Sans semaine planifiée, aucune charge : `null`. Une médiane paire est la moyenne des deux du milieu, arrondie.
 */
final class ChargeDeLaClasse
{
    /**
     * @param  list<SeanceDuProgramme>  $seances
     * @param  list<CarbonInterface>  $evaluations  l'ouverture de chaque évaluation
     * @return array{seances_minutes: int, facultatives_minutes: int, evaluations: array{min: int, max: int}, estimee: bool, semaines_planifiees: int}|null
     */
    public static function de(FenetreDuProgramme $fenetre, array $seances, array $evaluations): ?array
    {
        [$obligatoires, $facultatives, $estimees] = self::cumuls($fenetre, $seances);
        if ($obligatoires === []) {
            return null;
        }
        $parSemaine = [];
        foreach ($evaluations as $ouverture) {
            $semaine = $fenetre->semaineDe($ouverture);
            if ($semaine !== null) {
                $parSemaine[$semaine] = ($parSemaine[$semaine] ?? 0) + 1;
            }
        }

        $planifiees = array_keys($obligatoires);
        $nombres = array_map(static fn (int $s): int => $parSemaine[$s] ?? 0, $planifiees);

        return [
            'seances_minutes' => self::mediane(array_values($obligatoires)),
            'facultatives_minutes' => self::mediane(array_map(static fn (int $s): int => $facultatives[$s] ?? 0, $planifiees)),
            'evaluations' => ['min' => min($nombres), 'max' => max($nombres)],
            'estimee' => array_intersect_key($estimees, $obligatoires) !== [],
            'semaines_planifiees' => count($planifiees),
        ];
    }

    /**
     * Par semaine : les minutes des séances non facultatives, celles des facultatives, et les semaines où une durée
     * est estimée.
     *
     * @param  list<SeanceDuProgramme>  $seances
     * @return array{0: array<int, int>, 1: array<int, int>, 2: array<int, true>}
     */
    private static function cumuls(FenetreDuProgramme $fenetre, array $seances): array
    {
        $obligatoires = $facultatives = $estimees = [];
        foreach ($seances as $seance) {
            $semaine = $fenetre->semaineDe($seance->debut);
            if ($semaine === null) {
                continue;
            }
            if ($seance->facultative()) {
                $facultatives[$semaine] = ($facultatives[$semaine] ?? 0) + $seance->dureeEnMinutes();
            } else {
                $obligatoires[$semaine] = ($obligatoires[$semaine] ?? 0) + $seance->dureeEnMinutes();
            }
            if ($seance->finEstimee) {
                $estimees[$semaine] = true;
            }
        }

        return [$obligatoires, $facultatives, $estimees];
    }

    /** @param  list<int>  $valeurs */
    private static function mediane(array $valeurs): int
    {
        if ($valeurs === []) {
            return 0;
        }
        sort($valeurs);
        $milieu = intdiv(count($valeurs), 2);

        return count($valeurs) % 2 === 1 ? $valeurs[$milieu] : (int) round(($valeurs[$milieu - 1] + $valeurs[$milieu]) / 2);
    }
}
