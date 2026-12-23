<?php

declare(strict_types=1);

namespace App\Services\Seances;

use App\Models\Seance;
use App\Models\User;
use App\Services\Audience\ClasseAudienceSource;

/**
 * Les participants d'une séance locale : UNE règle, lue par le détail
 * ({@see LocalSeanceDetailReader}) et par `GET …/participants`. Chaque route garde
 * sa forme ; aucune ne recompte à sa façon.
 *
 * - L'enseignant est le RESPONSABLE de la séance, à défaut son auteur
 *   ({@see ResponsableDeSeance::enseignantDe()}, #1908), cherché dans l'établissement de
 *   la séance. Sans compte valide (aucun, ou d'un autre établissement) : `null`, jamais
 *   un enseignant fictif.
 * - Les élèves : les élèves actifs de la classe de la séance
 *   ({@see ClasseAudienceSource::studentsOf()}).
 * - Le total : l'enseignant s'il existe, plus les élèves.
 */
final class ParticipantsDeSeanceLocale
{
    public function __construct(private readonly ClasseAudienceSource $audience) {}

    /**
     * @return array{enseignant: User|null, eleves: list<User>, total: int}
     */
    public function de(Seance $seance): array
    {
        $enseignant = User::query()->where('institution_id', $seance->institution_id)->find($seance->created_by);
        $enseignant = $enseignant instanceof User ? $enseignant : null;
        $eleves = array_values($this->audience->studentsOf($seance)->all());

        return [
            'enseignant' => $enseignant,
            'eleves' => $eleves,
            'total' => ($enseignant === null ? 0 : 1) + count($eleves),
        ];
    }
}
