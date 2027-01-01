<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\Seance;
use App\Services\Seances\SeanceCalendarProjection;
use Carbon\CarbonImmutable;

/**
 * frontend_lms#913 (F2) : une séance du programme, lue par le volet de l'école ({@see SeancesDeLaClasse}).
 *
 * - `identifiant` : celui de l'espace de l'école, que la fiche de séance accepte (local, ou KLASSCI).
 * - `fin` : la fin connue (`fin_seance`), sinon le début plus la durée supposée de l'affichage
 *   ({@see SeanceCalendarProjection::DUREE_SUPPOSEE_HEURES}), et `finEstimee` le dit.
 */
final readonly class SeanceDuProgramme
{
    private function __construct(
        public Seance $seance,
        public int $identifiant,
        public ?string $enseignant,
        public CarbonImmutable $debut,
        public CarbonImmutable $fin,
        public bool $finEstimee,
    ) {}

    /** Une séance sans début n'est pas au programme : `null`. */
    public static function depuis(Seance $seance, int $identifiant, ?string $enseignant): ?self
    {
        $debut = $seance->date_seance;
        if ($debut === null) {
            return null;
        }
        $debut = CarbonImmutable::instance($debut)->utc();
        $fin = $seance->fin_seance === null ? null : CarbonImmutable::instance($seance->fin_seance)->utc();

        return new self(
            $seance,
            $identifiant,
            $enseignant,
            $debut,
            $fin ?? $debut->addHours(SeanceCalendarProjection::DUREE_SUPPOSEE_HEURES),
            $fin === null,
        );
    }

    public function facultative(): bool
    {
        return $this->seance->facultative === true;
    }

    public function dureeEnMinutes(): int
    {
        return (int) max(0, $this->debut->diffInMinutes($this->fin, false));
    }
}
