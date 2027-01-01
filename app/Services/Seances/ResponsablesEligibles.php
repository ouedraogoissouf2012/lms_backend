<?php

declare(strict_types=1);

namespace App\Services\Seances;

use App\Enums\Role;
use App\Exceptions\BusinessException;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * lms_backend#1941, point 3 : qui peut être RESPONSABLE d'une séance locale ({@see ResponsableDeSeance}).
 * Décision du user du 01/01/2027 : la gestion le choisit, en création et en modification, parmi les seuls
 * ÉLIGIBLES de la classe et de la matière.
 *
 * ## Les éligibles ({@see de()})
 *
 * Les enseignants de l'école, comptes en attente d'activation compris, affectés au couple :
 * - le formateur du couple (`classe_matiere.enseignant_id`), le seul qu'il désigne ;
 * - les enseignants des lignes de la grille hebdomadaire EN VIGUEUR de cette classe pour cette
 *   matière (`lignes_emploi_du_temps`) : la grille confie déjà à l'enseignant de sa ligne les
 *   séances qu'elle génère (`GenerationDesSeances`), qui peut ne pas être le formateur.
 *
 * Sans classe ou sans matière, personne.
 *
 * ## Le choix reçu ({@see choisi()})
 *
 * - la gestion nomme un éligible, ou `null`, qui laisse la séance à la gestion ;
 * - l'enseignant ne nomme que lui-même : il reste le responsable de la séance qu'il crée ou anime ;
 * - tout autre choix est refusé, 422 {@see REASON}.
 */
final class ResponsablesEligibles
{
    public const REASON = 'responsable_non_eligible';

    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * Les éligibles du couple, par nom.
     *
     * @return Collection<int, User>
     */
    public function de(int $ecole, ?int $classeId, ?int $matiereId): Collection
    {
        if ($classeId === null || $matiereId === null) {
            return new Collection;
        }

        $duCouple = $this->db->table('classe_matiere')
            ->where('classe_id', $classeId)
            ->where('matiere_id', $matiereId)
            ->select('enseignant_id');
        $deLaGrille = $this->db->table('lignes_emploi_du_temps as ligne')
            ->join('emplois_du_temps as emploi', 'emploi.id', '=', 'ligne.emploi_du_temps_id')
            ->where('emploi.institution_id', $ecole)
            ->where('emploi.classe_id', $classeId)
            ->where('emploi.en_vigueur', true)
            ->where('ligne.matiere_id', $matiereId)
            ->select('ligne.enseignant_id');

        return User::query()->withoutGlobalScope('institution')
            ->where('institution_id', $ecole)
            ->whereIn('role', Role::Enseignant->aliases())
            // SONDE D74 (a revertir) : tout enseignant de l'ecole devient eligible.
            ->where(static fn (Builder $affectes): Builder => $affectes->whereNotNull('id')->orWhereIn('id', $duCouple)->orWhereIn('id', $deLaGrille))
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /**
     * Le responsable que `$acteur` nomme (`responsable_id` reçu), pour ce couple.
     *
     * @throws BusinessException 422 {@see REASON}
     */
    public function choisi(User $acteur, int $ecole, ?int $classeId, ?int $matiereId, mixed $choix): ?User
    {
        if ($acteur->isTeacher()) {
            return self::exiger(is_numeric($choix) && (int) $choix === (int) $acteur->id ? $acteur : null);
        }

        if ($choix === null) {
            return null;
        }

        return self::exiger(is_numeric($choix) ? $this->de($ecole, $classeId, $matiereId)->find((int) $choix) : null);
    }

    /** @throws BusinessException 422 {@see REASON} */
    private static function exiger(?User $compte): User
    {
        if (! $compte instanceof User) {
            throw new BusinessException(
                'Ce responsable n\'est pas éligible : seuls les enseignants de la classe pour cette matière peuvent l\'être.',
                422,
                null,
                self::REASON,
            );
        }

        return $compte;
    }
}
