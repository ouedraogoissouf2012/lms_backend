<?php

declare(strict_types=1);

namespace App\Services\Attendances\Presence;

use Carbon\CarbonInterface;

/**
 * #1885 — ce qu'il faut pour dire la présence des participants d'une salle : leurs intervalles de connexion
 * ({@see IntervallesDeConnexion}), le seuil de l'école ({@see ReglagesDeLaPresence}) et l'instant de la lecture.
 */
final readonly class ContexteDePresence
{
    /** @param  array<int, list<array{0: CarbonInterface, 1: CarbonInterface|null}>>  $intervallesParCompte */
    public function __construct(
        public array $intervallesParCompte,
        public int $seuil,
        public CarbonInterface $maintenant,
    ) {}

    /** Le temps CUMULÉ d'un participant, reconnexions comprises (union de ses intervalles), en minutes entières. */
    public function minutesDe(?int $compte): int
    {
        $intervalles = $compte === null ? [] : ($this->intervallesParCompte[$compte] ?? []);
        if ($intervalles === []) {
            return 0;
        }
        $debut = $intervalles[0][0];
        foreach ($intervalles as [$entree]) {
            $debut = $entree->lessThan($debut) ? $entree : $debut;
        }

        return intdiv(UnionDesIntervalles::secondes($intervalles, $debut, $this->maintenant), 60);
    }
}
