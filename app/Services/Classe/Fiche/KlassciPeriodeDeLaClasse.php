<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\Classe;
use Carbon\CarbonInterface;

/** École KLASSCI : aucune période dans le LMS ({@see PeriodeDeLaClasse}). */
final class KlassciPeriodeDeLaClasse implements PeriodeDeLaClasse
{
    public function de(Classe $classe, CarbonInterface $aujourdhui): ?array
    {
        return $this->desClasses([$classe], $aujourdhui)[$classe->id] ?? null;
    }

    public function desClasses(array $classes, CarbonInterface $aujourdhui): array
    {
        return array_fill_keys(array_map(static fn (Classe $classe): int => $classe->id, $classes), null);
    }
}
