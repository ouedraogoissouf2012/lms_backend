<?php

declare(strict_types=1);

namespace App\Services\Seances;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Les jours qu'une liste de séances lit (#1941), dans les deux sources ({@see SeancesListReader}).
 *
 * - {@see aVenir()} : `GET /lms/seances/upcoming`. Du jour à `jours` jours ; la séance déjà terminée en
 *   est retirée ({@see FenetreVisio::sansLesPassees()}). Le comportement d'avant, inchangé.
 * - {@see entre()} : `GET /lms/seances`. Du `du` au `au` inclus ; TOUTES les séances, passées comprises.
 *
 * Les bornes sont des jours, rendues telles quelles dans `meta` (`date_debut`, `date_fin`).
 */
final readonly class PlageDeSeances
{
    private function __construct(
        private CarbonImmutable $du,
        private CarbonImmutable $au,
        // L'instant avant lequel une séance terminée est retirée ; `null` : aucune ne l'est.
        private ?CarbonImmutable $passeesAvant,
    ) {}

    /**
     * `jours` n'est pas borné ici : `upcoming` lit `days` sans règle, et un nombre négatif y donne une
     * plage renversée, donc vide. Le garder est la condition de « upcoming ne change pas ».
     */
    public static function aVenir(int $jours): self
    {
        $maintenant = Carbon::now()->toImmutable();

        return new self($maintenant->startOfDay(), $maintenant->addDays($jours)->startOfDay(), $maintenant);
    }

    /**
     * @throws InvalidArgumentException `au` avant `du` : la requête le refuse (422) avant d'arriver ici.
     */
    public static function entre(CarbonInterface $du, CarbonInterface $au): self
    {
        $premier = CarbonImmutable::instance($du)->startOfDay();
        $dernier = CarbonImmutable::instance($au)->startOfDay();
        if ($dernier->lessThan($premier)) {
            throw new InvalidArgumentException('Une plage de séances ne finit pas avant de commencer.');
        }

        return new self($premier, $dernier, Carbon::now()->toImmutable());
    }

    /** Le premier jour, `AAAA-MM-JJ`. */
    public function dateDebut(): string
    {
        return $this->du->format('Y-m-d');
    }

    /** Le dernier jour, `AAAA-MM-JJ`, compris. */
    public function dateFin(): string
    {
        return $this->au->format('Y-m-d');
    }

    /**
     * Les cartes de la plage que la liste garde : sans les séances terminées pour {@see aVenir()},
     * toutes pour {@see entre()}. L'ordre est celui de la source.
     *
     * @param  iterable<array-key, array<string, mixed>>  $cartes
     * @return list<array<string, mixed>>
     */
    public function garder(iterable $cartes): array
    {
        if ($this->passeesAvant !== null) {
            return FenetreVisio::sansLesPassees($cartes, $this->passeesAvant);
        }

        return array_values(is_array($cartes) ? $cartes : iterator_to_array($cartes, false));
    }
}
