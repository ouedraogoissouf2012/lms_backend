<?php

declare(strict_types=1);

namespace App\Services\Visio;

use App\Models\Seance;
use App\Models\User;
use App\Services\Seances\ResponsableDeSeance;
use Illuminate\Database\Eloquent\Builder;

final class VisioActorAuthorization
{
    public const NOT_AUTHORIZED = 'actor_not_authorized';

    /**
     * Le refus rendu quand {@see canManage()} dit non : une seule forme pour les
     * routes qui gèrent une visio.
     *
     * @return array{success: false, message: string, reason: string}
     */
    public static function managementRefusal(): array
    {
        return [
            'success' => false,
            'message' => 'Vous ne pouvez pas gérer cette visio',
            'reason' => self::NOT_AUTHORIZED,
        ];
    }

    public function canManage(Seance $seance, User $actor): bool
    {
        if ($seance->institution_id !== $actor->institution_id) {
            return false;
        }

        return $actor->isManager() || $this->teacherOwns($seance, $actor);
    }

    public function canValidate(Seance $seance, User $actor, User $target): bool
    {
        return $this->canManage($seance, $actor)
            || ($actor->isStudent() && $actor->is($target));
    }

    public function teacherOwns(Seance $seance, User $teacher): bool
    {
        if (! $teacher->isTeacher()) {
            return false;
        }

        // #1881 : la séance porte l'identité d'ENSEIGNANT KLASSCI, comparée à celle de l'enseignant SEULE. Accepter
        // aussi son numéro de compte ouvrait la collision de #707 : un collègue dont le compte égale l'identité de
        // l'enseignant devenait propriétaire de sa séance.
        if ($seance->klassci_enseignant_id !== null) {
            return is_numeric($teacher->klassci_enseignant_id)
                && (int) $teacher->klassci_enseignant_id === (int) $seance->klassci_enseignant_id;
        }

        // #1908 : sans identité KLASSCI, la séance est à son RESPONSABLE, à défaut à son auteur.
        $responsable = ResponsableDeSeance::idDe($seance);

        return $responsable !== null && $responsable === (int) $teacher->id;
    }

    /**
     * La forme REQUÊTE de la même règle : les séances que `$teacher` gère, comme
     * {@see canManage()} le dit d'une séance (son établissement, puis
     * {@see teacherOwns()}). Une seule règle, deux formes, liées par un test
     * d'équivalence (patron de `TeacherOwnershipScope` : `applyToLessons` et
     * `ownsLesson`). Sans établissement, aucune séance.
     *
     * @param  Builder<Seance>  $seances
     */
    public function limitToTeacherSeances(Builder $seances, User $teacher): void
    {
        if (! is_int($teacher->institution_id)) {
            $seances->whereRaw('1 = 0');

            return;
        }

        // L'identité d'ENSEIGNANT seule, comme teacherOwns() (#1881).
        $identite = is_numeric($teacher->klassci_enseignant_id) ? (int) $teacher->klassci_enseignant_id : null;

        $seances->where($seances->qualifyColumn('institution_id'), $teacher->institution_id)
            ->where(static function (Builder $proprietaire) use ($identite, $teacher, $seances): void {
                if ($identite !== null) {
                    $proprietaire->where($seances->qualifyColumn('klassci_enseignant_id'), $identite);
                }
                $proprietaire->orWhere(static function (Builder $locale) use ($seances, $teacher): void {
                    $locale->whereNull($seances->qualifyColumn('klassci_enseignant_id'));
                    // #1908 : son responsable, à défaut son auteur, comme teacherOwns().
                    ResponsableDeSeance::limiter($locale, (int) $teacher->id);
                });
            });
    }
}
