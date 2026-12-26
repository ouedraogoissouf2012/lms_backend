<?php

declare(strict_types=1);

namespace App\Services\Ecole;

use App\Enums\FuseauHoraire;

/**
 * lms#1936 (décision P10) : le fuseau horaire d'une école, rangé sous `institutions.settings.fuseau` (`{zone}`). Les
 * heures des rappels de séance et de la fiche de classe s'y affichent. Une zone stockée hors de la liste fermée
 * ({@see FuseauHoraire}) retombe sur le défaut, GMT.
 */
final readonly class FuseauDeLEcole implements SectionDeReglages
{
    public const CLE = 'fuseau';

    private function __construct(public FuseauHoraire $zone) {}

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
        $lue = is_array($stockes) && is_string($stockes['zone'] ?? null) ? FuseauHoraire::tryFrom($stockes['zone']) : null;

        return new self($lue ?? FuseauHoraire::DEFAUT);
    }

    /** @return array{zone: list<string>} */
    public static function regles(): array
    {
        $zones = array_map(static fn (FuseauHoraire $f): string => $f->value, FuseauHoraire::cases());

        return ['zone' => ['required', 'string', 'in:'.implode(',', $zones)]];
    }

    /**
     * @param  array<string, mixed>  $saisie
     * @return array{zone: string}
     */
    public static function saisis(array $saisie): array
    {
        return self::depuis($saisie)->enTableau();
    }

    /** @return array{zone: string} */
    public function enTableau(): array
    {
        return ['zone' => $this->zone->value];
    }
}
