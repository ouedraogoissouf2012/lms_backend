<?php

declare(strict_types=1);

namespace App\Services\Ecole;

/**
 * Une section de seuils des réglages d'une école, lue et écrite par la même porte (#1704, #1885) : `GET|PUT` sous
 * `permission:suivi.reglages`, écriture sous verrou ({@see ReglagesDeLEcole::remplacer()}), journal avant/après.
 */
interface SectionDeReglages
{
    /** La clé sous `institutions.settings`. */
    public static function cle(): string;

    public static function depuis(mixed $stockes): self;

    /** @return array<string, list<string>> */
    public static function regles(): array;

    /**
     * @param  array<string, mixed>  $saisie
     * @return array<string, int>
     */
    public static function saisis(array $saisie): array;

    /** @return array<string, int> */
    public function enTableau(): array;
}
