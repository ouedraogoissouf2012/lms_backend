<?php

declare(strict_types=1);

namespace App\Services\Ecole;

/**
 * Une section des réglages d'une école, lue et écrite par la même porte (#1704, #1885, lms#1936) : `GET|PUT` sous la
 * permission que pose la route, écriture sous verrou ({@see ReglagesDeLEcole::remplacer()}), journal avant/après.
 * Ses valeurs sont des scalaires : des seuils entiers (décrochage, présence), des oui/non et des délais (rappels de
 * séance), une zone (fuseau horaire).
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
     * @return array<string, int|bool|string>
     */
    public static function saisis(array $saisie): array;

    /** @return array<string, int|bool|string> */
    public function enTableau(): array;
}
