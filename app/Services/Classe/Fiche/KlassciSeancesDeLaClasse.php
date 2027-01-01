<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\Classe;
use App\Models\Seance;
use App\Services\Seances\KlassciSeanceDesigneeStricte;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * École KLASSCI : la séance du miroir désigne la classe par son identité KLASSCI (`klassci_classe_id`), et
 * l'identifiant de l'espace est `klassci_seance_id`, le seul que la fiche de séance accepte
 * ({@see KlassciSeanceDesigneeStricte}). Une ligne sans identité KLASSCI ne pourrait pas être ouverte : elle
 * n'est pas listée. Une classe sans identité KLASSCI n'a aucune séance. L'enseignant est le nom que le miroir
 * garde (`enseignant_nom`).
 */
final class KlassciSeancesDeLaClasse implements SeancesDeLaClasse
{
    public function dans(Classe $classe, CarbonInterface $du, CarbonInterface $au): array
    {
        return $this->dansLesPlages([new PlageDeLaClasse($classe, $du, $au)])[$classe->id] ?? [];
    }

    public function dansLesPlages(array $plages): array
    {
        $parClasse = LocalesSeancesDeLaClasse::parPlage(
            $plages,
            'klassci_classe_id',
            static fn (Classe $classe): ?int => is_numeric($classe->klassci_id) ? (int) $classe->klassci_id : null,
            static fn (Builder $seances): Builder => $seances->whereNotNull('klassci_seance_id'),
        );

        $lues = [];
        foreach ($parClasse as $classe => $seances) {
            $lues[$classe] = [];
            foreach ($seances as $seance) {
                $lue = self::lue($seance);
                if ($lue !== null) {
                    $lues[$classe][] = $lue;
                }
            }
        }

        return $lues;
    }

    private static function lue(Seance $seance): ?SeanceDuProgramme
    {
        return $seance->klassci_seance_id === null ? null : SeanceDuProgramme::depuis($seance, $seance->klassci_seance_id, $seance->enseignant_nom);
    }
}
