<?php

declare(strict_types=1);

namespace App\Services\Rappels;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * lms#1936 (R6) : QUAND un rappel de séance est dû. Fonction pure : ni base, ni horloge, l'instant est passé par
 * l'appelant. La commande `seances:rappeler` la lit chaque minute ; la fiche de classe (F2) la lira pour annoncer les
 * prochains envois.
 *
 * - Un palier est un délai en minutes avant le début ; un palier nul (« aucun ») n'a pas d'échéance.
 * - Un palier est dû de son échéance à {@see FENETRE_MINUTES} après : un passage manqué (redémarrage, file lente) est
 *   rattrapé, un rappel trop tardif ne part pas.
 * - Jamais à partir du début de la séance, même dans la fenêtre.
 */
final class EcheancesDuRappel
{
    public const FENETRE_MINUTES = 10;

    /**
     * L'instant d'envoi de chaque palier, du plus tôt au plus tard.
     *
     * @param  list<int>  $paliers
     * @return array<int, CarbonImmutable> palier => instant d'envoi
     */
    public static function de(CarbonInterface $debut, array $paliers): array
    {
        $echeances = [];
        foreach ($paliers as $palier) {
            if ($palier > 0) {
                $echeances[$palier] = CarbonImmutable::instance($debut)->subMinutes($palier);
            }
        }
        krsort($echeances);

        return $echeances;
    }

    /**
     * Les paliers dus à `$maintenant`.
     *
     * @param  list<int>  $paliers
     * @return list<int>
     */
    public static function dus(CarbonInterface $debut, array $paliers, CarbonInterface $maintenant): array
    {
        if ($maintenant->greaterThanOrEqualTo($debut)) {
            return [];
        }

        $dus = [];
        foreach (self::de($debut, $paliers) as $palier => $instant) {
            if ($instant->lessThanOrEqualTo($maintenant) && $maintenant->lessThan($instant->addMinutes(self::FENETRE_MINUTES))) {
                $dus[] = $palier;
            }
        }

        return $dus;
    }

    /**
     * Pour chaque palier, la plage des débuts de séance qu'il peut viser à `$maintenant` : le sens inverse de
     * {@see dus()}, pour CHERCHER les séances (bornes incluses ; `dus()` tranche ensuite à la seconde).
     *
     * @param  list<int>  $paliers
     * @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}> palier => [premier début, dernier début]
     */
    public static function debutsVises(CarbonInterface $maintenant, array $paliers): array
    {
        $plages = [];
        foreach (array_unique($paliers) as $palier) {
            if ($palier > 0) {
                $dernier = CarbonImmutable::instance($maintenant)->addMinutes($palier);
                $plages[$palier] = [$dernier->subMinutes(self::FENETRE_MINUTES), $dernier];
            }
        }

        return $plages;
    }
}
