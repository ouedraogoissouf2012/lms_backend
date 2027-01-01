<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\Institution;
use App\Services\Roster\RosterAuthorityFactory;
use App\Services\Suivi\Decrochage\EvaluationsDeLaClasse;
use App\Services\Suivi\Decrochage\KlassciEvaluationsDeLaClasse;
use App\Services\Suivi\Decrochage\LocalEvaluationsDeLaClasse;

/**
 * frontend_lms#913 (F2) : les lectures de la fiche qui changent avec le volet de l'école, choisies ENSEMBLE, à
 * l'appel, par l'école de la classe et au seul {@see RosterAuthorityFactory} : jamais un volet à moitié choisi, ni
 * celui de la première école servie par un contrôleur gardé sur la route.
 */
final readonly class VoletDeLaFiche
{
    private function __construct(
        public SeancesDeLaClasse $seances,
        public EnseignantsDeLaClasse $enseignants,
        public PeriodeDeLaClasse $periode,
        public PresencesDeLEleve $presences,
        public EvaluationsDeLaClasse $evaluations,
    ) {}

    public static function de(?Institution $ecole, RosterAuthorityFactory $autorites): self
    {
        return new self(
            $autorites->sourceForInstitution($ecole, KlassciSeancesDeLaClasse::class, LocalesSeancesDeLaClasse::class),
            $autorites->sourceForInstitution($ecole, KlassciEnseignantsDeLaClasse::class, LocauxEnseignantsDeLaClasse::class),
            $autorites->sourceForInstitution($ecole, KlassciPeriodeDeLaClasse::class, LocalePeriodeDeLaClasse::class),
            $autorites->sourceForInstitution($ecole, KlassciPresencesDeLEleve::class, LocalesPresencesDeLEleve::class),
            $autorites->sourceForInstitution($ecole, KlassciEvaluationsDeLaClasse::class, LocalEvaluationsDeLaClasse::class),
        );
    }
}
