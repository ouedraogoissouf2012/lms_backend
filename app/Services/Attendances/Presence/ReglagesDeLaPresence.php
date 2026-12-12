<?php

declare(strict_types=1);

namespace App\Services\Attendances\Presence;

use App\Services\Ecole\ReglagesDeLEcole;
use App\Services\Ecole\SectionDeReglages;
use App\Services\Ecole\SeuilsBornes;

/**
 * #1885 : le seuil de présence d'une école, rangé dans `institutions.settings.presence` : la part du temps de la séance
 * qu'un élève doit passer en visio pour être compté présent ({@see PresenceCalculee}). 50 % par défaut, de 1 à 100.
 *
 * Dans une école KLASSCI, le calcul reste indicatif : l'appel se saisit dans KLASSCI, et le LMS n'y écrit aucune marque.
 */
final readonly class ReglagesDeLaPresence implements SectionDeReglages
{
    use SeuilsBornes;

    public const CLE = 'presence';

    /** Le seuil d'une école qui ne l'a pas réglé. */
    public const SEUIL_PAR_DEFAUT = 50;

    /** @var array<string, array{defaut: int, min: int, max: int}> */
    public const SEUILS = [
        'seuil_pourcentage' => ['defaut' => self::SEUIL_PAR_DEFAUT, 'min' => 1, 'max' => 100],
    ];

    private function __construct(public int $seuilPourcentage) {}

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
        return new self(self::borne($stockes, 'seuil_pourcentage'));
    }

    /** @return array{seuil_pourcentage: int} */
    public function enTableau(): array
    {
        return ['seuil_pourcentage' => $this->seuilPourcentage];
    }
}
