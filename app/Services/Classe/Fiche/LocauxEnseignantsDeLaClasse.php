<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\Classe;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** École du LMS : le formateur désigné par matière dans la classe (`classe_matiere.enseignant_id`). */
final class LocauxEnseignantsDeLaClasse implements EnseignantsDeLaClasse
{
    public function de(Classe $classe): array
    {
        $ecole = $classe->institution_id;

        return self::regroupes(DB::table('classe_matiere as cm')
            ->join('matieres as m', static fn (JoinClause $j) => $j->on('m.id', '=', 'cm.matiere_id')->where('m.institution_id', $ecole))
            ->join('users as u', static fn (JoinClause $j) => $j->on('u.id', '=', 'cm.enseignant_id')->where('u.institution_id', $ecole))
            ->where('cm.classe_id', $classe->id)
            ->whereNull('u.deleted_at')
            ->orderBy('u.name')->orderBy('u.id')->orderBy('m.libelle')
            ->get(['u.id', 'u.name', 'm.libelle']));
    }

    /**
     * Une ligne par couple (enseignant, matière), triée : un enseignant par compte, ses matières sans doublon.
     *
     * @param  Collection<int, \stdClass>  $lignes
     * @return list<array{id: int, nom: string, matieres: list<string>}>
     */
    public static function regroupes(Collection $lignes): array
    {
        $enseignants = [];
        foreach ($lignes as $ligne) {
            $id = is_numeric($ligne->id ?? null) ? (int) $ligne->id : null;
            if ($id === null) {
                continue;
            }
            $enseignants[$id] ??= ['id' => $id, 'nom' => is_string($ligne->name ?? null) ? $ligne->name : '', 'matieres' => []];
            $matiere = is_string($ligne->libelle ?? null) ? $ligne->libelle : null;
            if ($matiere !== null && ! in_array($matiere, $enseignants[$id]['matieres'], true)) {
                $enseignants[$id]['matieres'][] = $matiere;
            }
        }

        return array_values($enseignants);
    }
}
