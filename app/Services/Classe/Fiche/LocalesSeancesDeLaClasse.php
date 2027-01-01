<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\Classe;
use App\Models\Seance;
use App\Models\User;
use App\Services\Seances\ResponsableDeSeance;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * École créée depuis le LMS : la séance désigne la classe par `classe_id`, et l'identifiant de l'espace est l'id
 * local. L'enseignant est celui qui l'anime ({@see ResponsableDeSeance::idDe()}), les noms lus en une requête.
 */
final class LocalesSeancesDeLaClasse implements SeancesDeLaClasse
{
    public function dans(Classe $classe, CarbonInterface $du, CarbonInterface $au): array
    {
        $seances = self::bornees($classe->institution_id, $du, $au)->where('classe_id', $classe->id)->get();
        $ids = array_values(array_filter($seances->map(static fn (Seance $s): ?int => ResponsableDeSeance::idDe($s))->all()));
        $noms = $ids === [] ? [] : User::query()->where('institution_id', $classe->institution_id)->whereKey($ids)->pluck('name', 'id')->all();

        $lues = [];
        foreach ($seances as $seance) {
            $nom = $noms[ResponsableDeSeance::idDe($seance) ?? 0] ?? null;
            $lue = SeanceDuProgramme::depuis($seance, $seance->id, is_string($nom) ? $nom : null);
            if ($lue !== null) {
                $lues[] = $lue;
            }
        }

        return $lues;
    }

    /**
     * Les séances actives, non archivées, de l'établissement, sur la plage : la base des deux volets.
     *
     * @return Builder<Seance>
     */
    public static function bornees(?int $institutionId, CarbonInterface $du, CarbonInterface $au): Builder
    {
        return Seance::query()
            ->where('institution_id', $institutionId)
            ->where('is_active', true)
            ->whereNull('archived_at')
            ->whereBetween('date_seance', [$du, $au])
            ->orderBy('date_seance')
            ->orderBy('id');
    }
}
