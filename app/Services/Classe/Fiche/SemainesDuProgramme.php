<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use Carbon\CarbonInterface;

/**
 * frontend_lms#913 (F2) : le programme semaine par semaine. Chaque semaine de la plage est rendue, même vide (le
 * front montre les congés) ; chaque élément tombe dans la semaine de son jour dans le fuseau de l'école
 * ({@see FenetreDuProgramme::semaineDe()}), dans l'ordre reçu.
 */
final class SemainesDuProgramme
{
    /**
     * @param  list<array{quand: CarbonInterface, ligne: array<string, mixed>}>  $seances
     * @param  list<array{quand: CarbonInterface, ligne: array<string, mixed>}>  $evaluations
     * @return list<array{debut: string, fin: string, seances: list<array<string, mixed>>, evaluations: list<array<string, mixed>>}>
     */
    public static function ranger(FenetreDuProgramme $fenetre, array $seances, array $evaluations): array
    {
        $semaines = array_map(
            static fn (array $semaine): array => [...$semaine, 'seances' => [], 'evaluations' => []],
            $fenetre->semaines(),
        );
        foreach (['seances' => $seances, 'evaluations' => $evaluations] as $genre => $elements) {
            foreach ($elements as $element) {
                $index = $fenetre->semaineDe($element['quand']);
                if ($index !== null && isset($semaines[$index])) {
                    $semaines[$index][$genre][] = $element['ligne'];
                }
            }
        }

        return $semaines;
    }
}
