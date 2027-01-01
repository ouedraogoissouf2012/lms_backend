<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

/** Les identifiants d'une colonne lue, en entiers ; une valeur non numérique est écartée, jamais devinée. */
final class Entiers
{
    /**
     * @param  array<mixed>  $valeurs
     * @return list<int>
     */
    public static function de(array $valeurs): array
    {
        $entiers = [];
        foreach ($valeurs as $valeur) {
            if (is_numeric($valeur)) {
                $entiers[] = (int) $valeur;
            }
        }

        return $entiers;
    }
}
