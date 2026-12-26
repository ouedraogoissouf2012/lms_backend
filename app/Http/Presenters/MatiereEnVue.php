<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Models\Matiere;

/**
 * La vue d'une matière locale rendue après son écriture (#1653), commune à la création et à la
 * modification : l'écran relit la même forme après l'une et l'autre (`MatiereCreated`).
 *
 * Un coefficient ou un crédit absent est rendu `null`, jamais 0 ni 1 (#1909).
 */
final class MatiereEnVue
{
    /** @return array{id: int, libelle: string, code: string|null, description: string|null, coefficient: int|null, credit: int|null, filiere: array{id: int, nom: string, code: string|null}|null, niveau: array{id: int, nom: string, code: string|null}|null} */
    public static function de(Matiere $matiere): array
    {
        return [
            'id' => $matiere->id,
            'libelle' => (string) $matiere->libelle,
            'code' => $matiere->code === null ? null : (string) $matiere->code,
            'description' => $matiere->description === null ? null : (string) $matiere->description,
            'coefficient' => $matiere->coefficient,
            'credit' => $matiere->credit,
            // #1648 B : la filière et le niveau LOCAUX, `null` sans rattachement.
            'filiere' => ElementDeStructureEnVue::resume($matiere->filiereLocale),
            'niveau' => ElementDeStructureEnVue::resume($matiere->niveauLocale),
        ];
    }
}
