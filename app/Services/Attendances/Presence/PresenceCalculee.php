<?php

declare(strict_types=1);

namespace App\Services\Attendances\Presence;

use App\Enums\AttendanceMark;
use App\Services\AttendanceStatusService;
use Carbon\CarbonInterface;

/**
 * #1885 — la présence d'un élève, déduite de son temps en visio (ARRÊT 1 validé le 12/12). Fonction pure.
 *
 * - Le temps est l'UNION de ses intervalles de connexion, coupés à la base ({@see BaseDeLaSeance}) et à l'instant
 *   présent : une séance en cours ne compte que le temps écoulé, rapporté à toute sa durée.
 * - Sous le seuil de l'école (`ReglagesDeLaPresence`, 50 % par défaut), ou sans connexion : `absent`.
 * - Au seuil ou au-dessus : `late` si la première entrée dépasse le début du retard de plus de
 *   {@see AttendanceStatusService::RETARD_SEUIL_MINUTES} minutes, sinon `present`.
 *
 * Le seuil se compare en entiers (secondes × 100 ≥ seuil × durée) : 49,9 % n'atteint pas 50 %.
 */
final readonly class PresenceCalculee
{
    private function __construct(
        public AttendanceMark $marque,
        public int $pourcentage,
        public int $secondes,
        public ?CarbonInterface $premiereEntree,
        public string $base,
    ) {}

    /** @param  list<array{0: CarbonInterface, 1: CarbonInterface|null}>  $intervalles */
    public static function calculer(array $intervalles, BaseDeLaSeance $base, int $seuil, CarbonInterface $maintenant): self
    {
        $fin = $maintenant->lessThan($base->fin) ? $maintenant : $base->fin;
        $secondes = $fin->greaterThan($base->debut) ? UnionDesIntervalles::secondes($intervalles, $base->debut, $fin) : 0;
        $duree = $base->secondes();
        $premiere = self::premiereEntree($intervalles);
        $limiteDuRetard = $base->debutDuRetard->getTimestamp() + AttendanceStatusService::RETARD_SEUIL_MINUTES * 60;

        $marque = match (true) {
            $secondes * 100 < $seuil * $duree => AttendanceMark::Absent,
            $premiere !== null && $premiere->getTimestamp() > $limiteDuRetard => AttendanceMark::Late,
            default => AttendanceMark::Present,
        };

        return new self($marque, min(100, intdiv($secondes * 100, $duree)), $secondes, $premiere, $base->nature);
    }

    /** @param  list<array{0: CarbonInterface, 1: CarbonInterface|null}>  $intervalles */
    private static function premiereEntree(array $intervalles): ?CarbonInterface
    {
        $premiere = null;
        foreach ($intervalles as [$entree]) {
            if ($premiere === null || $entree->lessThan($premiere)) {
                $premiere = $entree;
            }
        }

        return $premiere;
    }
}
