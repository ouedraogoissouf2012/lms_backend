<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Exceptions\BusinessException;
use App\Models\Classe;
use App\Models\User;
use App\Services\Enrollment\EnrollmentSource;

/**
 * frontend_lms#913 (F2) : qui lit la fiche d'une classe.
 *
 * | Lecteur | Réponse |
 * |---|---|
 * | gestion de l'école ({@see User::isManager()}) | la fiche |
 * | enseignant de la classe (`formateur`), par {@see EnrollmentSource::classeIdsForTeacher()} (les deux volets) | la fiche |
 * | apprenant inscrit et actif, par {@see EnrollmentSource::localClasseIdsFor()} (la règle de l'admission) | la fiche |
 * | tout autre compte de l'école | 403 |
 *
 * La classe d'une autre école est déjà introuvable (404) avant d'arriver ici, et le supradmin de la plateforme,
 * sans école, n'atteint pas la route (403 de `etablissement.requis`). Le port des inscriptions choisit sa source à
 * chaque appel, par l'école du compte : jamais celle de la première école servie.
 */
final class AccesALaFicheDeClasse
{
    public function __construct(private readonly EnrollmentSource $inscriptions) {}

    /** @throws BusinessException 403 */
    public function lecteur(Classe $classe, User $compte): LecteurDeLaFiche
    {
        if ($compte->isManager()) {
            return LecteurDeLaFiche::Gestion;
        }

        if ($compte->isTeacher()) {
            if (in_array($classe->id, $this->inscriptions->classeIdsForTeacher($compte), true)) {
                return LecteurDeLaFiche::Formateur;
            }

            throw new BusinessException('Vous n\'enseignez pas dans cette classe.', 403, null, 'class_not_taught');
        }

        if ($compte->isStudent() && in_array($classe->id, $this->inscriptions->localClasseIdsFor($compte), true)) {
            return LecteurDeLaFiche::Apprenant;
        }

        throw new BusinessException('Vous n\'êtes pas inscrit dans cette classe.', 403, null, 'not_in_class');
    }
}
