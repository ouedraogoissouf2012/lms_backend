<?php

declare(strict_types=1);

namespace App\Services\Suivi\Decrochage;

use App\Models\Chapter;
use App\Models\Classe;
use App\Models\Lesson;
use App\Models\User;
use App\Services\Visio\Recording\DiffusionDesEnregistrements;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * #1704, règle « chapitres non ouverts » : la part des chapitres de la classe que l'élève n'a
 * jamais ouverts.
 *
 * - Les chapitres : ceux des leçons PUBLIÉES de la classe (`lessons.classe_id`, la règle de lecture
 *   des élèves, `LessonReadScope`), publiées depuis au moins 7 jours : un chapitre d'hier n'est pas
 *   encore un retard. Un chapitre ou une leçon supprimés ne comptent pas.
 * - Ouvert : une ligne `chapter_progress` existe pour l'élève ; la règle lit son existence, jamais
 *   son temps. Depuis #913 D1 (frontend_lms#950, en production le 26/12/2026 à 19:29Z), l'écran écrit
 *   l'ouverture dès l'affichage du chapitre (`POST /chapters/{id}/time` à 0 s, une fois par chapitre)
 *   et `ChapterTimeRecorder::record()` crée la ligne même à 0 s : un chapitre affiché, même brièvement,
 *   compte comme ouvert. Règle figée par `UnChapitreAfficheEstOuvertTest` (#1968).
 * - Limite historique (déclarée, #1968) : avant cette date, la ligne n'était écrite qu'au premier
 *   temps enregistré ou à la fin du chapitre. Un chapitre affiché avant le 26/12/2026 à 19:29Z sans
 *   aucun temps enregistré reste compté comme non ouvert : aucune trace ne permet de le reconstituer.
 * - #1917 : un enregistrement que l'élève ne voit pas ne compte pas pour lui (Diffusion refusée, ou
 *   Réutilisation refusée et élève arrivé après le cours) : il ne peut pas l'ouvrir. Le total est donc
 *   PAR élève.
 */
final class ChapitresNonOuverts
{
    public const DELAI_JOURS = 7;

    public function __construct(private readonly DiffusionDesEnregistrements $diffusion) {}

    /**
     * @param  Collection<int, User>  $eleves
     * @return array{totaux: array<int, int>, ouverts: array<int, int>} par compte : les chapitres qu'il voit, et ceux qu'il a ouverts
     */
    public function de(Classe $classe, Collection $eleves, CarbonInterface $maintenant): array
    {
        $institutionId = (int) $classe->institution_id;
        $publieesAvant = $maintenant->copy()->subDays(self::DELAI_JOURS);

        $lecons = Lesson::query()->withoutGlobalScope('institution')
            ->where('institution_id', $institutionId)
            ->where('classe_id', $classe->id)
            ->published()
            ->where('published_at', '<=', $publieesAvant)
            ->pluck('id')
            ->all();
        /** @var list<int> $chapitres */
        $chapitres = $lecons === [] ? [] : Chapter::query()->withoutGlobalScope('institution')
            ->where('institution_id', $institutionId)
            ->whereIn('lesson_id', $lecons)
            ->pluck('id')
            ->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)
            ->all();

        // Chaque élève a SES chapitres : une vidéo qu'il ne voit pas n'est pas un retard (#1917).
        $masques = $this->diffusion->masquesParCompte($eleves, $chapitres);
        $totaux = [];
        foreach ($eleves as $eleve) {
            $totaux[$eleve->id] = count(array_diff($chapitres, $masques[$eleve->id] ?? []));
        }

        return ['totaux' => $totaux, 'ouverts' => $this->ouverts($chapitres, $eleves, $masques)];
    }

    /**
     * Par compte, les chapitres qu'il voit et qu'il a ouverts.
     *
     * Les chapitres et les élèves sont déjà ceux de l'école : la ligne de progression n'a pas à porter
     * son `institution_id`, qu'une ligne ancienne peut ne pas avoir.
     *
     * @param  list<int>  $chapitres
     * @param  Collection<int, User>  $eleves
     * @param  array<int, list<int>>  $masques
     * @return array<int, int>
     */
    private function ouverts(array $chapitres, Collection $eleves, array $masques): array
    {
        if ($chapitres === [] || $eleves->isEmpty()) {
            return [];
        }

        $ouverts = [];
        $lignes = DB::table('chapter_progress')
            ->whereIn('chapter_id', $chapitres)
            ->whereIn('user_id', $eleves->map(static fn (User $eleve): int => $eleve->id)->all())
            // FALSIFICATION (a revertir) : les lignes a 0 s, ecrites des l affichage, ne comptent plus.
            ->where('time_spent_seconds', '>', 0)
            ->distinct()
            ->get(['user_id', 'chapter_id']);

        foreach ($lignes as $ligne) {
            $compte = is_numeric($ligne->user_id) ? (int) $ligne->user_id : 0;
            $chapitre = is_numeric($ligne->chapter_id) ? (int) $ligne->chapter_id : 0;
            if (! in_array($chapitre, $masques[$compte] ?? [], true)) {
                $ouverts[$compte] = ($ouverts[$compte] ?? 0) + 1;
            }
        }

        return $ouverts;
    }
}
