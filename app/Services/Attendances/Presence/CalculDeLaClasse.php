<?php

declare(strict_types=1);

namespace App\Services\Attendances\Presence;

use Carbon\CarbonInterface;

/**
 * #1885 lot 2 — la présence calculée de chaque élève d'une séance, lue UNE fois pour toute la classe
 * ({@see PresencesDeLaClasse}). L'appel la montre, et la finalisation l'écrit.
 *
 * `provisoire` : la base n'est pas close (visio non terminée, et fin prévue pas encore passée). Le temps ne compte alors
 * que ce qui s'est écoulé, rapporté à TOUTE la base : presque toute la classe serait absente. Un calcul provisoire
 * s'affiche, mais il n'est jamais posé, ni par l'écran ni par le serveur (ARRÊT 1 validé le 13/12).
 */
final readonly class CalculDeLaClasse
{
    /** @param  array<int, list<array{0: CarbonInterface, 1: CarbonInterface|null}>>  $intervallesParCompte */
    public function __construct(
        public BaseDeLaSeance $base,
        public int $seuil,
        public bool $provisoire,
        private array $intervallesParCompte,
        private CarbonInterface $maintenant,
    ) {}

    public function de(int $compte): PresenceCalculee
    {
        return PresenceCalculee::calculer($this->intervallesParCompte[$compte] ?? [], $this->base, $this->seuil, $this->maintenant);
    }

    /**
     * La forme de l'appel (`presence_calculee`) : la marque calculée, le temps cumulé et la base, en minutes entières.
     *
     * @return array{mark: string, pourcentage: int, minutes: int, minutes_base: int, base: string, provisoire: bool}
     */
    public function enTableau(int $compte): array
    {
        $presence = $this->de($compte);

        return [
            'mark' => $presence->marque->value,
            'pourcentage' => $presence->pourcentage,
            'minutes' => intdiv($presence->secondes, 60),
            'minutes_base' => intdiv($this->base->secondes(), 60),
            'base' => $presence->base,
            'provisoire' => $this->provisoire,
        ];
    }
}
