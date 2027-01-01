<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\Classe;
use App\Services\Enrollment\KlassciEnrollmentSource;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * École KLASSCI : l'enseignant affecté ACTIF (`matiere_enseignant`) à l'une des matières de la classe, par leur
 * identité KLASSCI, la règle de {@see KlassciEnrollmentSource::classeIdsForTeacher()} lue dans l'autre sens.
 */
final class KlassciEnseignantsDeLaClasse implements EnseignantsDeLaClasse
{
    public function de(Classe $classe): array
    {
        $ecole = $classe->institution_id;

        return LocauxEnseignantsDeLaClasse::regroupes(DB::table('classe_matiere as cm')
            ->join('matieres as m', static fn (JoinClause $j) => $j->on('m.id', '=', 'cm.matiere_id')->where('m.institution_id', $ecole))
            ->join('matiere_enseignant as me', static fn (JoinClause $j) => $j->on('me.klassci_matiere_id', '=', 'm.klassci_id')
                ->where('me.institution_id', $ecole)->where('me.status', 'active'))
            ->join('users as u', static fn (JoinClause $j) => $j->on('u.klassci_enseignant_id', '=', 'me.klassci_enseignant_id')
                ->where('u.institution_id', $ecole))
            ->where('cm.classe_id', $classe->id)
            ->whereNull('u.deleted_at')
            ->distinct()
            ->orderBy('u.name')->orderBy('u.id')->orderBy('m.libelle')
            ->get(['u.id', 'u.name', 'm.libelle']));
    }
}
