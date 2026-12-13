<?php

declare(strict_types=1);

namespace App\Services\Suivi\Decrochage;

use App\Services\Ecole\ReglagesDeLEcole;
use App\Services\Ecole\SectionDeReglages;
use App\Services\Ecole\SeuilsBornes;

/**
 * #1704 : les seuils de l'alerte de décrochage d'une école, rangés dans
 * `institutions.settings.decrochage`. Chaque seuil a un défaut et des bornes ({@see SeuilsBornes}).
 */
final readonly class ReglagesDuDecrochage implements SectionDeReglages
{
    use SeuilsBornes;

    public const CLE = 'decrochage';

    /** @var array<string, array{defaut: int, min: int, max: int}> */
    public const SEUILS = [
        'jours_sans_connexion' => ['defaut' => 7, 'min' => 1, 'max' => 90],
        'remises_manquees' => ['defaut' => 2, 'min' => 1, 'max' => 20],
        'part_chapitres_non_ouverts' => ['defaut' => 50, 'min' => 1, 'max' => 100],
    ];

    private function __construct(
        public int $joursSansConnexion,
        public int $remisesManquees,
        public int $partChapitresNonOuverts,
    ) {}

    public static function cle(): string
    {
        return self::CLE;
    }

    public static function deLEcole(?int $institutionId): self
    {
        return self::depuis(ReglagesDeLEcole::stockes($institutionId, self::CLE));
    }

    public static function depuis(mixed $stockes): self
    {
        return new self(
            self::borne($stockes, 'jours_sans_connexion'),
            self::borne($stockes, 'remises_manquees'),
            self::borne($stockes, 'part_chapitres_non_ouverts'),
        );
    }

    /** @return array{jours_sans_connexion: int, remises_manquees: int, part_chapitres_non_ouverts: int} */
    public function enTableau(): array
    {
        return [
            'jours_sans_connexion' => $this->joursSansConnexion,
            'remises_manquees' => $this->remisesManquees,
            'part_chapitres_non_ouverts' => $this->partChapitresNonOuverts,
        ];
    }
}
