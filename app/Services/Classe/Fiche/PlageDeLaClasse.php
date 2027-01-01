<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\Classe;
use Carbon\CarbonInterface;

/**
 * frontend_lms#913 (F4b) : une classe et la plage de ses séances (instants, bornes incluses). Chaque classe lue en lot
 * a la sienne ({@see SeancesDeLaClasse::dansLesPlages()}) : la fenêtre par défaut suit la sous-période de la classe.
 */
final readonly class PlageDeLaClasse
{
    public function __construct(
        public Classe $classe,
        public CarbonInterface $du,
        public CarbonInterface $au,
    ) {}

    public function contient(CarbonInterface $instant): bool
    {
        return $instant->greaterThanOrEqualTo($this->du) && $instant->lessThanOrEqualTo($this->au);
    }
}
