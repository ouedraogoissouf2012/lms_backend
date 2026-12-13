<?php

declare(strict_types=1);

namespace App\Services\Ecole;

/**
 * Les seuils réglables d'une école, chacun avec un défaut et des bornes (#1704, #1885). La classe qui l'utilise
 * déclare `public const SEUILS = ['cle' => ['defaut' => int, 'min' => int, 'max' => int], …]`.
 *
 * Une valeur stockée absente, non entière ou hors bornes retombe sur le défaut, comme `settings.seuil_reussite`
 * (`BilanDeClasse::seuil`). Les mêmes bornes valident la saisie de l'administration.
 */
trait SeuilsBornes
{
    /** @return array<string, list<string>> les règles de validation de la saisie, des mêmes bornes */
    public static function regles(): array
    {
        $regles = [];
        foreach (self::SEUILS as $cle => $borne) {
            $regles[$cle] = ['required', 'integer', 'min:'.$borne['min'], 'max:'.$borne['max']];
        }

        return $regles;
    }

    /**
     * @param  array<string, mixed>  $saisie
     * @return array<string, int> chaque seuil de la saisie validée, en entier ; les autres clés sont ignorées
     */
    public static function saisis(array $saisie): array
    {
        return array_map(static fn (mixed $v): int => is_numeric($v) ? (int) $v : 0, array_intersect_key($saisie, self::SEUILS));
    }

    private static function borne(mixed $stockes, string $cle): int
    {
        $borne = self::SEUILS[$cle];
        $lue = is_array($stockes) ? ($stockes[$cle] ?? null) : null;

        return is_int($lue) && $lue >= $borne['min'] && $lue <= $borne['max'] ? $lue : $borne['defaut'];
    }
}
