<?php

declare(strict_types=1);

namespace App\Services\Audience;

use App\Models\Classe;
use App\Models\User;
use App\Services\Enrollment\EnrollmentSource;
use Illuminate\Support\Collection;

/**
 * Les élèves d'une classe, à avertir : la SEULE règle, partagée par l'audience d'une séance
 * ({@see LocalClasseAudienceSource::studentsOf()}) et la publication d'une leçon
 * (`DispatchLessonPublishedNotifications`, D614).
 *
 * - Les inscrits de la classe par le port qui décide l'admission, dans son sens inverse
 *   (`EnrollmentSource::localStudentIdsOf`, C40) : un élève qui peut lire la leçon, ou entrer
 *   dans la séance, est averti, et réciproquement. La source suit l'autorité de l'école DE LA
 *   CLASSE : le pivot actif en école autonome ; le pivot actif puis le miroir `user_classes`
 *   en école KLASSCI. Aucun appel KLASSCI.
 * - Bornés explicitement à l'établissement : le scope multi-tenant est inerte dans un job, où
 *   les avertissements partent.
 * - Élèves au sens du prédicat de rôle (`isStudent()`), jamais un rôle écrit en dur.
 */
final class ElevesDeLaClasse
{
    public function __construct(private readonly EnrollmentSource $inscriptions) {}

    /**
     * Un établissement nul est comparé tel quel, comme l'audience d'une séance le faisait
     * avant l'extraction : celle-ci ne change aucun comportement.
     *
     * @return Collection<int, User>
     */
    public function de(Classe $classe, ?int $institutionId): Collection
    {
        return $this->desClasses([$classe], $institutionId)[$classe->id] ?? new Collection;
    }

    /**
     * frontend_lms#913 (F4b) : la même règle pour plusieurs classes d'un même établissement, en un nombre de requêtes
     * qui ne dépend pas du nombre de classes ({@see EnrollmentSource::localStudentIdsOfClasses()}).
     *
     * @param  list<Classe>  $classes
     * @return array<int, Collection<int, User>> par id de classe, dans l'ordre reçu
     */
    public function desClasses(array $classes, ?int $institutionId): array
    {
        $inscrits = $this->inscriptions->localStudentIdsOfClasses($classes);
        if ($inscrits === []) {
            return [];
        }

        $eleves = User::query()
            ->whereKey(array_values(array_unique(array_merge(...array_values($inscrits)))))
            ->where('institution_id', $institutionId)
            ->orderBy('id')
            ->get()
            ->filter(static fn (User $eleve): bool => (is_numeric($eleve->institution_id) ? (int) $eleve->institution_id : null) === $institutionId
                && $eleve->isStudent())
            ->keyBy('id');

        return array_map(static fn (array $ids): Collection => $eleves->only($ids)->values(), $inscrits);
    }
}
