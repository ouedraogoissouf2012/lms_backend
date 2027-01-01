<?php

declare(strict_types=1);

namespace App\Services\Enrollment;

use App\Models\Classe;
use App\Models\Institution;
use App\Models\User;
use App\Services\Roster\RosterAuthorityFactory;

/**
 * La source des inscriptions de l'école du compte, choisie à CHAQUE appel par son
 * autorité (D410, ADR-EI-01 « même port, autre source ») :
 *
 * - école KLASSCI : {@see CompositeEnrollmentSource} (le pivot actif, puis le repli
 *   sur le miroir `user_classes`) ;
 * - école autonome : {@see LocalEnrollmentSource}, le pivot de l'établissement SEUL.
 *   Le miroir KLASSCI gardé d'avant une bascule n'admet personne (D57).
 *
 * L'école est celle du COMPTE lu (ou de la CLASSE, dans le sens inverse), et non
 * le seul tenant : en requête, les deux coïncident ; hors requête (un job, une
 * commande), la règle tient sans tenant. Un compte sans établissement : la source
 * KLASSCI.
 *
 * Pourquoi un délégant, et pas une liaison par école : les lecteurs reçoivent le port
 * par leur CONSTRUCTEUR, et ils sont tenus par des contrôleurs que Laravel garde sur
 * l'objet Route (`ChapterOriginalController` tient `ChapterReadGate`). Une source
 * choisie à la construction resterait celle de la première école servie (règle 3).
 * Les deux méthodes suivent la même autorité : jamais un port à moitié choisi.
 */
final class EnrollmentSourceDeLEcole implements EnrollmentSource
{
    public function __construct(private readonly RosterAuthorityFactory $autorites) {}

    public function localClasseIdsFor(User $user): array
    {
        return $this->sourceDuCompte($user)->localClasseIdsFor($user);
    }

    public function classeIdsForTeacher(User $teacher): array
    {
        return $this->sourceDuCompte($teacher)->classeIdsForTeacher($teacher);
    }

    /**
     * Par l'établissement de la CLASSE, et non par le tenant : les avertissements
     * visio lisent ce sens depuis un job qui n'entre pas le tenant (C40, D454).
     * Une classe sans établissement : la source KLASSCI.
     */
    public function localStudentIdsOf(Classe $classe): array
    {
        return $this->localStudentIdsOfClasses([$classe])[$classe->id] ?? [];
    }

    /**
     * frontend_lms#913 (F4b) : chaque classe par la source de SON établissement. Les écoles non chargées sont lues en
     * une requête ; les classes d'une même source, en un seul lot.
     */
    public function localStudentIdsOfClasses(array $classes): array
    {
        $ids = array_fill_keys(array_map(static fn (Classe $classe): int => $classe->id, $classes), []);
        $lots = [];
        foreach ($this->ecolesDe($classes) as $i => $ecole) {
            $source = $this->autorites->sourceForInstitution($ecole, CompositeEnrollmentSource::class, LocalEnrollmentSource::class);
            $lots[$source::class] ??= ['source' => $source, 'classes' => []];
            $lots[$source::class]['classes'][] = $classes[$i];
        }
        foreach ($lots as $lot) {
            $ids = array_replace($ids, $lot['source']->localStudentIdsOfClasses($lot['classes']));
        }

        return $ids;
    }

    /**
     * L'établissement de chaque classe, dans l'ordre reçu : la relation si elle est chargée, sinon une seule lecture.
     *
     * @param  list<Classe>  $classes
     * @return list<Institution|null>
     */
    private function ecolesDe(array $classes): array
    {
        $aLire = [];
        foreach ($classes as $classe) {
            if (! $classe->relationLoaded('institution') && is_int($classe->institution_id)) {
                $aLire[] = $classe->institution_id;
            }
        }
        $lues = $aLire === [] ? collect() : Institution::query()->whereKey(array_values(array_unique($aLire)))->get()->keyBy('id');

        return array_map(static fn (Classe $classe): ?Institution => $classe->relationLoaded('institution')
            ? $classe->institution
            : ($classe->institution_id === null ? null : $lues->get($classe->institution_id)), $classes);
    }

    private function sourceDuCompte(User $compte): EnrollmentSource
    {
        return $this->autorites->sourceForAccount($compte, CompositeEnrollmentSource::class, LocalEnrollmentSource::class);
    }
}
