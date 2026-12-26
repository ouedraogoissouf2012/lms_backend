<?php

declare(strict_types=1);

namespace App\Services\Seances;

use App\Models\Classe;
use App\Models\Matiere;
use App\Models\Seance;
use App\Models\SeanceUserHidden;
use App\Models\User;
use App\Services\Attendances\Appel\LocalSaisieDeLAppel;
use App\Services\Classe\ClassesAtteintes;
use App\Services\Enrollment\InscriptionNonActive;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Les séances qu'un compte VOIT dans une école créée depuis le LMS, et leur forme
 * de calendrier : la règle UNIQUE de la liste (lot 3d) et du détail. Le détail ne
 * montre ainsi jamais ce que la liste cache, ni l'inverse.
 *
 * ## Qui voit quoi (D119)
 *
 * | Appelant | Séances lues |
 * |---|---|
 * | gestion (`isManager()`) | toutes celles de l'école |
 * | enseignant | celles qu'il anime : son responsable, à défaut son auteur ({@see ResponsableDeSeance}, #1908) |
 * | apprenant, et tout rôle non reconnu (#941) | celles de ses classes à inscription ACTIVE (D57), moins celles qu'il a masquées |
 *
 * Toutes les lectures sont bornées EXPLICITEMENT à l'établissement : le scope
 * global est fail-open sans tenant.
 *
 * Extrait de {@see LocalSeancesListReader}, sans changement de comportement.
 */
final class SeancesLocalesVisibles
{
    public function __construct(
        private readonly SeanceCalendarProjection $projection,
        private readonly LocalModificationDeSeance $modification,
        private readonly LocalSaisieDeLAppel $appel,
    ) {}

    /** @return Builder<Seance> */
    public function pour(User $user, int $institution): Builder
    {
        $seances = $this->bornees($institution);

        if ($user->isManager()) {
            return $seances;
        }

        if ($user->isTeacher()) {
            ResponsableDeSeance::limiter($seances, (int) $user->id);

            return $seances;
        }

        return $this->deSesClasses($seances, $user, $institution);
    }

    /** @return Builder<Seance> */
    public function bornees(int $institution): Builder
    {
        return Seance::query()->where('institution_id', $institution)->where('is_active', true);
    }

    /**
     * @param  Builder<Seance>  $seances
     * @return Builder<Seance>
     */
    public function deSesClasses(Builder $seances, User $user, int $institution): Builder
    {
        return self::parClasses($seances, $this->sesClasses($user, $institution), $user);
    }

    /**
     * Les séances qu'une inscription ACTIVE lui ouvrirait, là où sa ligne n'est pas
     * active (D57) : la règle de l'apprenant, rejouée sur ses lignes non actives. Le
     * détail en tire son 409 `enrolment_not_active` (#1095) ; rien n'y est lu.
     *
     * @return Builder<Seance>
     */
    public function deSesInscriptionsNonActives(User $user, int $institution): Builder
    {
        return self::parClasses(
            $this->bornees($institution),
            InscriptionNonActive::classes(Classe::query()->where('institution_id', $institution), $user),
            $user,
        );
    }

    /**
     * @param  Builder<Seance>  $seances
     * @param  Builder<Classe>  $classes
     * @return Builder<Seance>
     */
    private static function parClasses(Builder $seances, Builder $classes, User $user): Builder
    {
        return $seances
            ->whereIn('classe_id', $classes->select('classes.id'))
            ->whereNotIn($seances->qualifyColumn('id'), SeanceUserHidden::query()->where('user_id', $user->id)->select('seance_id'));
    }

    /** @return Builder<Classe> */
    public function sesClasses(User $user, int $institution): Builder
    {
        return ClassesAtteintes::inscrites(Classe::query()->where('institution_id', $institution), $user);
    }

    /**
     * Les séances lues, dans la forme du calendrier. Le nom des enseignants (le
     * responsable de chaque séance, à défaut son auteur, #1908), les classes et
     * les matières sont lus en une requête chacun.
     *
     * Chaque carte dit si CE lecteur peut la modifier (`can_be_edited`, #1121), à
     * la même source que la modification : le front n'a rien à déduire.
     *
     * Et si le compte du responsable attend son activation (`enseignant.activation_en_attente`,
     * #1941), lu dans la même requête que son nom ({@see self::invitation()}).
     *
     * @param  Collection<int, Seance>  $lues
     * @return list<array<string, mixed>>
     */
    public function projeter(Collection $lues, int $institution, User $lecteur): array
    {
        $enseignants = User::query()
            ->where('institution_id', $institution)
            ->whereIn('id', $lues->map(static fn (Seance $s): ?int => ResponsableDeSeance::idDe($s))->filter()->unique()->values()->all())
            ->get(['id', 'name', 'activation_en_attente'])
            ->keyBy('id');

        $classes = $this->classesDe($lues->pluck('classe_id')->filter()->unique()->values()->all(), $institution);
        $matieres = $this->matieresDe($lues->pluck('matiere_id')->filter()->unique()->values()->all(), $institution);

        return array_values($lues->map(function (Seance $seance) use ($enseignants, $classes, $matieres, $lecteur): array {
            $responsable = ResponsableDeSeance::idDe($seance);
            $enseignant = $responsable !== null ? $enseignants->get($responsable) : null;
            $classe = $seance->classe_id !== null ? ($classes[$seance->classe_id] ?? null) : null;
            $matiere = $seance->matiere_id !== null ? ($matieres[$seance->matiere_id] ?? null) : null;

            return $this->projection->project($seance, SeanceIdentite::locale($seance, $enseignant?->name, self::invitation($enseignant, $lecteur), $classe, $matiere))
                + [
                    'can_be_edited' => $this->modification->peutModifier($seance, $lecteur),
                    // front#719 : ce lecteur peut-il faire l'appel ? La porte de l'appel le dit.
                    'can_take_attendance' => $this->appel->peutSaisir($seance, $lecteur),
                ];
        })->all());
    }

    /**
     * #1941 : le compte du responsable attend-il son activation ? La gestion seule le lit : elle
     * peut renvoyer le lien. `null` pour tout autre lecteur, et sans responsable de l'établissement.
     */
    private static function invitation(?User $responsable, User $lecteur): ?bool
    {
        return $responsable !== null && $lecteur->isManager() ? $responsable->activation_en_attente : null;
    }

    /**
     * Le libellé actuel des matières des séances lues, dans l'établissement.
     * Une requête pour toutes.
     *
     * @param  array<int, mixed>  $ids
     * @return array<int, string>
     */
    private function matieresDe(array $ids, int $institution): array
    {
        if ($ids === []) {
            return [];
        }

        $matieres = [];
        foreach (Matiere::query()->where('institution_id', $institution)->whereIn('id', $ids)->get(['id', 'libelle']) as $matiere) {
            $matieres[$matiere->id] = $matiere->libelle;
        }

        return $matieres;
    }

    /**
     * Les classes des séances lues, dans l'établissement : leur libellé et leurs
     * inscriptions actives d'élèves de l'établissement, comme `/proxy/classes`.
     * Une requête pour toutes.
     *
     * @param  array<int, mixed>  $ids
     * @return array<int, array{nom: string, effectif: int}>
     */
    private function classesDe(array $ids, int $institution): array
    {
        if ($ids === []) {
            return [];
        }

        $classes = [];
        foreach (Classe::query()
            ->where('institution_id', $institution)
            ->whereIn('id', $ids)
            ->withCount(['etudiantsActifs as effectif' => static function ($inscrits) use ($institution): void {
                $inscrits->whereIn('users.id', User::query()->where('institution_id', $institution)->select('id'));
            }])
            ->get() as $classe) {
            $effectif = $classe->getAttribute('effectif');
            $classes[$classe->id] = ['nom' => $classe->libelle, 'effectif' => is_numeric($effectif) ? (int) $effectif : 0];
        }

        return $classes;
    }
}
