<?php

declare(strict_types=1);

namespace App\Services\Rappels;

use App\Enums\FuseauHoraire;
use Carbon\CarbonImmutable;

/**
 * lms#1936 (R6) : ce qu'un courriel de rappel dit, lu une fois par la tâche au moment d'envoyer. Les instants sont
 * DÉJÀ dans le fuseau de l'école.
 */
final readonly class RappelARediger
{
    public function __construct(
        public bool $pourLEnseignant,
        public bool $second,
        public int $palierMinutes,
        public string $nom,
        public string $matiere,
        public string $classe,
        public ?string $titre,
        public ?string $animateur,
        public string $ecole,
        public CarbonImmutable $debut,
        public ?CarbonImmutable $fin,
        public CarbonImmutable $envoyeLe,
        public FuseauHoraire $fuseau,
        public string $lienFiche,
        public string $lienParametres,
        public string $lienDesabonnement,
    ) {}
}
