<?php

declare(strict_types=1);

namespace App\Services\Seances;

use App\Models\Seance;
use App\Models\User;
use App\Services\Catalogue\CoupleDuProgramme;
use App\Services\Visio\VisioActorAuthorization;
use Illuminate\Database\Eloquent\Builder;

/**
 * #1908 — le RESPONSABLE d'une séance sans identité d'enseignant KLASSCI : l'enseignant qui l'anime,
 * distinct de son AUTEUR (`created_by`), gardé pour la traçabilité. Recette du 22/12 : une séance
 * programmée par l'administration gardait l'admin pour enseignant, et l'enseignante affectée au
 * couple classe + matière ne la voyait pas et ne pouvait pas la démarrer.
 *
 * ## Qui il est : `responsable_id`, à défaut `created_by`
 *
 * Le repli sur l'auteur garde la règle d'avant là où aucun responsable n'est écrit : une séance
 * créée par un enseignant avant #1908, une séance de l'emploi du temps (son auteur EST l'enseignant
 * de la ligne), un miroir KLASSCI sans identité d'enseignant (`SeanceCacheDataBuilder`). Une seule
 * règle, deux formes : {@see idDe()} pour une séance, {@see limiter()} pour une requête. Elles se
 * lisent dans {@see VisioActorAuthorization} (gestion, conflits d'horaire) et dans les listes.
 *
 * ## Qui le devient, à la création ({@see pourLaCreation()})
 *
 * - un enseignant qui crée sa séance en est le responsable, comme avant ;
 * - la gestion programme pour le formateur que la classe a pour cette matière (`classe_matiere`,
 *   {@see CoupleDuProgramme::formateur()}), s'il est un enseignant de l'établissement ;
 * - sinon aucun : la séance reste à la gestion.
 *
 * Le responsable est fixé à la création : réaffecter le couple ensuite ne déplace pas les séances
 * déjà programmées.
 */
final class ResponsableDeSeance
{
    public function __construct(private readonly CoupleDuProgramme $couple) {}

    /** Le compte qui anime la séance : son responsable, à défaut son auteur. */
    public static function idDe(Seance $seance): ?int
    {
        $id = $seance->getAttribute('responsable_id') ?? $seance->created_by;

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * La forme REQUÊTE de {@see idDe()} : les séances que `$compte` anime.
     *
     * @param  Builder<Seance>  $seances
     */
    public static function limiter(Builder $seances, int $compte): void
    {
        $responsable = $seances->qualifyColumn('responsable_id');

        $seances->where(static fn (Builder $siennes): Builder => $siennes
            ->where($responsable, $compte)
            ->orWhere(static fn (Builder $sansResponsable): Builder => $sansResponsable
                ->whereNull($responsable)
                ->where($seances->qualifyColumn('created_by'), $compte)));
    }

    /** L'enseignant qui anime la séance, dans son établissement ; `null` s'il n'y en a pas. */
    public static function enseignantDe(Seance $seance): ?User
    {
        $id = self::idDe($seance);
        $compte = $id === null ? null : User::query()->where('institution_id', $seance->institution_id)->find($id);

        return $compte instanceof User ? $compte : null;
    }

    /** Le responsable d'une séance que `$auteur` crée, pour sa classe et sa matière. */
    public function pourLaCreation(User $auteur, ?int $classeId, ?int $matiereId): ?User
    {
        if ($auteur->isTeacher()) {
            return $auteur;
        }

        $formateur = $classeId !== null && $matiereId !== null ? $this->couple->formateur($classeId, $matiereId) : null;
        if (! is_int($formateur)) {
            return null;
        }

        $compte = User::query()->where('institution_id', $auteur->institution_id)->find($formateur);

        return $compte instanceof User && $compte->isTeacher() ? $compte : null;
    }
}
