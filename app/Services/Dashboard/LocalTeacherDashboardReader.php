<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\Seance;
use App\Models\User;
use App\Services\Classe\LocalTeacherClassesReader;
use App\Services\Matiere\LocalTeacherMatieresReader;
use App\Services\Seances\LocalSeancesListReader;
use App\Services\Seances\PlageDeSeances;
use App\Services\Seances\ResponsableDeSeance;
use App\Services\Seances\SeanceCalendarProjection;
use App\Support\Catalogue\SourceLocale;
use Illuminate\Support\Carbon;

/**
 * Le tableau de bord de l'enseignant dans l'école en mode autonome (R4) : la
 * forme de `me/teacher-dashboard`, composée des sources locales existantes, sans
 * en recopier aucune. Aucun jeton, aucun appel KLASSCI, aucune écriture.
 *
 * - `matieres` et `classes` : celles de l'enseignant (lots 1 et 2), les classes
 *   avec leur effectif actif ;
 * - `prochaines_seances` : ses séances des {@see self::JOURS} prochains jours (lot 3d) ;
 * - `statistiques.heures` : ses séances, celles dont il est le responsable, à défaut
 *   l'auteur ({@see ResponsableDeSeance}, #1908), comme dans le lot 3d (D119). Une séance locale n'a pas d'heure de fin : elle ne compte pour
 *   effectuée qu'après sa fin ESTIMÉE, et la réponse le dit (`fin_estimee`).
 *
 * `evaluations` est ABSENT, et non vide : la fenêtre d'une évaluation locale
 * n'est pas lue ici. Une liste sans fenêtre affirmerait « 0 évaluation en cours ».
 *
 * `meta.source` dit au client que les identifiants sont LOCAUX ; la réponse
 * KLASSCI ne porte pas cette clé.
 *
 * @see docs/adr/2026-10-30-ecole-independante-01-meme-route-autre-source.md
 */
final class LocalTeacherDashboardReader implements TeacherDashboardReader
{
    /** Les séances à venir du tableau de bord, sur 30 jours. */
    public const JOURS = 30;

    public function __construct(
        private readonly LocalTeacherMatieresReader $matieres,
        private readonly LocalTeacherClassesReader $classes,
        private readonly LocalSeancesListReader $seances,
    ) {}

    public function dashboardFor(User $teacher): array
    {
        return [
            'success' => true,
            'data' => [
                'matieres' => $this->matieres->getMatieresForUser($teacher),
                'classes' => $this->classes->listFor($teacher),
                // L'enseignant passé ramène aussi le coordinateur à SES séances : la
                // lecture rend toute l'école à la gestion, puis filtre sur lui (#1908).
                'prochaines_seances' => $this->seances->getInRangeForUser($teacher, PlageDeSeances::aVenir(self::JOURS), $teacher->id, null)['data'],
                'statistiques' => ['heures' => $this->heures($teacher)],
            ],
            'meta' => ['source' => SourceLocale::LMS_LOCAL],
        ];
    }

    /**
     * @return array{total_seances: int, seances_effectuees: int, fin_estimee: true}
     */
    private function heures(User $teacher): array
    {
        $institution = $teacher->institution_id;
        if (! is_int($institution)) {
            return ['total_seances' => 0, 'seances_effectuees' => 0, 'fin_estimee' => true];
        }

        // Le même périmètre que la lecture des séances du lot 3d : l'établissement
        // explicite, les séances actives, celles qu'il anime.
        $siennes = Seance::query()
            ->where('institution_id', $institution)
            ->where('is_active', true)
            ->whereNotNull('date_seance');
        ResponsableDeSeance::limiter($siennes, (int) $teacher->id);

        $finEstimeePassee = Carbon::now()->subHours(SeanceCalendarProjection::DUREE_SUPPOSEE_HEURES);

        return [
            'total_seances' => (clone $siennes)->count(),
            'seances_effectuees' => (clone $siennes)->where('date_seance', '<=', $finEstimeePassee)->count(),
            'fin_estimee' => true,
        ];
    }
}
