<?php

declare(strict_types=1);

namespace App\Services\Seances;

use App\Enums\TypeDeSeance;
use App\Models\Seance;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Les listes de séances d'une école créée depuis le LMS, ou basculée
 * (ADR-EI-01, lot 3d). Aucun jeton, aucun appel à KLASSCI.
 *
 * Qui voit quoi (D119) : {@see SeancesLocalesVisibles}, la règle partagée avec le
 * détail d'une séance.
 *
 * L'enseignant d'une séance locale est son responsable, à défaut son auteur
 * ({@see ResponsableDeSeance}, #1908). Une séance sans classe n'est montrée à
 * aucun apprenant.
 *
 * Toutes les lectures sont bornées EXPLICITEMENT à l'établissement : le scope
 * global est fail-open sans tenant. Seules les séances actives d'une fenêtre
 * de dates sont lues, comme dans l'école créée depuis KLASSCI.
 */
final class LocalSeancesListReader implements SeancesListReader
{
    public function __construct(
        private readonly SeancesLocalesVisibles $visibles,
    ) {}

    public function getUpcomingForUser(User $user, int $days, ?int $teacherId, ?int $classeId, ?TypeDeSeance $type = null): array
    {
        $dateDebut = Carbon::now()->format('Y-m-d');
        $dateFin = Carbon::now()->addDays($days)->format('Y-m-d');
        $institution = $user->institution_id;

        $seances = [];
        if (is_int($institution)) {
            $visibles = $this->visibles->pour($user, $institution);
            // Comme dans l'école créée depuis KLASSCI : l'enseignant ne filtre que
            // pour la gestion ; la classe, pour tous, dans ce qu'ils voient déjà.
            if ($teacherId !== null && $user->isManager()) {
                ResponsableDeSeance::limiter($visibles, $teacherId);
            }
            if ($classeId !== null) {
                $visibles->where('classe_id', $classeId);
            }
            if ($type !== null) {
                $visibles->where('type_seance', $type->value);
            }
            // Depuis minuit : la séance terminée ce matin n'est plus « à venir » (FenetreVisio).
            $seances = FenetreVisio::sansLesPassees($this->lire($user, $visibles, $dateDebut, $dateFin, $institution), Carbon::now());
        }

        return [
            'data' => $seances,
            'meta' => [
                'total_seances' => count($seances),
                'date_debut' => $dateDebut,
                'date_fin' => $dateFin,
                'filtres' => [
                    'teacher_id' => $teacherId,
                    'classe_id' => $classeId,
                    'type' => $type?->value,
                ],
            ],
        ];
    }

    public function getMyTeachingForUser(User $user): array
    {
        $institution = $user->institution_id;
        if (! is_int($institution)) {
            return [];
        }

        [$dateDebut, $dateFin] = SeancesWindow::rolling();

        $siennes = $this->visibles->bornees($institution);
        ResponsableDeSeance::limiter($siennes, (int) $user->id);

        return $this->lire($user, $siennes, $dateDebut, $dateFin, $institution);
    }

    public function getMyClassesForUser(User $user): array
    {
        $institution = $user->institution_id;
        if (! is_int($institution) || ! $this->visibles->sesClasses($user, $institution)->exists()) {
            return ['classe_missing' => true];
        }

        [$dateDebut, $dateFin] = SeancesWindow::rolling();

        return $this->lire($user, $this->visibles->deSesClasses($this->visibles->bornees($institution), $user, $institution), $dateDebut, $dateFin, $institution);
    }

    /**
     * Les séances de la fenêtre, triées par date puis par identifiant, dans la
     * forme du calendrier. Le nom des auteurs est lu en UNE requête.
     *
     * @param  Builder<Seance>  $seances
     * @return list<array<string, mixed>>
     */
    private function lire(User $lecteur, Builder $seances, string $dateDebut, string $dateFin, int $institution): array
    {
        $lues = $seances
            ->withConnectedParticipantsCount()
            ->whereNotNull('date_seance')
            ->whereBetween('date_seance', [Carbon::parse($dateDebut)->startOfDay(), Carbon::parse($dateFin)->endOfDay()])
            ->orderBy('date_seance')
            ->orderBy($seances->qualifyColumn('id'))
            ->get();

        return $this->visibles->projeter($lues, $institution, $lecteur);
    }
}
