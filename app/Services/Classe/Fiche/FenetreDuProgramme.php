<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;

/**
 * frontend_lms#913 (F2) : la plage du programme, en semaines ENTIÈRES (du lundi au dimanche) du calendrier de
 * l'école. Une séance ou une évaluation se range dans la semaine de son jour dans ce fuseau ({@see semaineDe()}),
 * une seule règle pour le programme et pour la charge.
 *
 * - Demandée (`du`, `au`, dates de l'école) : étendue aux semaines entières qui les contiennent, au plus
 *   {@see PLAFOND_SEMAINES} (la requête le vérifie).
 * - Par défaut : la sous-période en cours ; sans elle, ou si elle dépasse le plafond, de {@see AVANT_SEMAINES}
 *   semaines avant à {@see APRES_SEMAINES} semaines après la semaine du jour.
 */
final readonly class FenetreDuProgramme
{
    public const PLAFOND_SEMAINES = 26;

    public const AVANT_SEMAINES = 8;

    public const APRES_SEMAINES = 4;

    private function __construct(public CarbonImmutable $du, public CarbonImmutable $au) {}

    /** @param  array{debut: string, fin: string}|null  $sousPeriode */
    public static function choisie(?string $du, ?string $au, ?array $sousPeriode, DateTimeZone $zone, CarbonInterface $maintenant): self
    {
        if ($du !== null && $au !== null) {
            return self::entre($du, $au, $zone);
        }

        $parDefaut = $sousPeriode === null ? null : self::entre($sousPeriode['debut'], $sousPeriode['fin'], $zone);
        if ($parDefaut !== null && $parDefaut->nombreDeSemaines() <= self::PLAFOND_SEMAINES) {
            return $parDefaut;
        }

        $semaine = CarbonImmutable::instance($maintenant)->setTimezone($zone)->startOfWeek(CarbonInterface::MONDAY);

        return new self($semaine->subWeeks(self::AVANT_SEMAINES), $semaine->addWeeks(self::APRES_SEMAINES)->endOfWeek(CarbonInterface::SUNDAY));
    }

    /** Le dernier jour accepté pour `au` : la fin de la dernière des {@see PLAFOND_SEMAINES} semaines. */
    public static function auPlusTard(string $du): string
    {
        return CarbonImmutable::parse($du)->startOfWeek(CarbonInterface::MONDAY)->addWeeks(self::PLAFOND_SEMAINES)->subDay()->toDateString();
    }

    public function debutUtc(): CarbonImmutable
    {
        return $this->du->utc();
    }

    public function finUtc(): CarbonImmutable
    {
        return $this->au->utc();
    }

    public function nombreDeSemaines(): int
    {
        return intdiv((int) $this->du->diffInDays($this->au->addSecond()), 7);
    }

    /** L'index (à partir de 0) de la semaine qui contient cet instant, dans le fuseau de l'école ; `null` hors plage. */
    public function semaineDe(CarbonInterface $instant): ?int
    {
        $jour = CarbonImmutable::instance($instant)->setTimezone($this->du->getTimezone());
        if ($jour->lessThan($this->du) || $jour->greaterThan($this->au)) {
            return null;
        }

        return intdiv((int) $this->du->diffInDays($jour), 7);
    }

    /** @return list<array{debut: string, fin: string}> les semaines, dans l'ordre */
    public function semaines(): array
    {
        $semaines = [];
        for ($i = 0, $n = $this->nombreDeSemaines(); $i < $n; $i++) {
            $lundi = $this->du->addWeeks($i);
            $semaines[] = ['debut' => $lundi->toDateString(), 'fin' => $lundi->addDays(6)->toDateString()];
        }

        return $semaines;
    }

    /** @return array{du: string, au: string} */
    public function enTableau(): array
    {
        return ['du' => $this->du->toDateString(), 'au' => $this->au->toDateString()];
    }

    private static function entre(string $du, string $au, DateTimeZone $zone): self
    {
        return new self(
            CarbonImmutable::parse($du, $zone)->startOfWeek(CarbonInterface::MONDAY),
            CarbonImmutable::parse($au, $zone)->endOfWeek(CarbonInterface::SUNDAY),
        );
    }
}
