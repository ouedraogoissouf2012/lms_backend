<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\Classe;
use App\Services\Seances\KlassciSeanceDesigneeStricte;
use Carbon\CarbonInterface;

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
        if ($classe->klassci_id === null) {
            return [];
        }

        $lues = [];
        $seances = LocalesSeancesDeLaClasse::bornees($classe->institution_id, $du, $au)
            ->where('klassci_classe_id', $classe->klassci_id)
            ->whereNotNull('klassci_seance_id')
            ->get();
        foreach ($seances as $seance) {
            $lue = $seance->klassci_seance_id === null ? null : SeanceDuProgramme::depuis($seance, $seance->klassci_seance_id, $seance->enseignant_nom);
            if ($lue !== null) {
                $lues[] = $lue;
            }
        }

        return $lues;
    }
}
