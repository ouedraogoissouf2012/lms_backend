<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Enums\SeanceRecordingStatus;
use App\Models\Chapter;
use App\Models\Lesson;
use App\Models\SeanceRecording;
use App\Models\User;
use App\Services\Chapter\ChapterReadGate;
use App\Services\Lesson\LessonReadScope;
use App\Services\Visio\Recording\DiffusionDesEnregistrements;
use Illuminate\Support\Facades\DB;

/**
 * frontend_lms#913 (F2) : l'enregistrement de chaque séance, tel que CE lecteur peut l'atteindre, sans requête par
 * séance ni par enregistrement.
 *
 * - `disponible` : le dernier enregistrement prêt de la séance, dont le chapitre existe, dont la leçon se lit par ce
 *   compte ({@see LessonReadScope::apply()}, la forme en requête de {@see ChapterReadGate}) et que la Diffusion ne
 *   lui masque pas ; avec la leçon et le chapitre à ouvrir, et, pour l'apprenant, s'il l'a déjà ouvert (une ligne
 *   `chapter_progress`, la définition d'« ouvert » du décrochage).
 * - `non_diffuse`, `reserve_aux_presents` : masqué par la Diffusion, et pourquoi
 *   ({@see DiffusionDesEnregistrements::motifsPour()}) ; aucun lien.
 * - `en_preparation` : aucun enregistrement prêt, un en cours (captation, envoi ou traitement).
 * - Absent : aucun enregistrement, un échec, ou une leçon que ce compte ne lit pas (inexistante pour lui, la règle
 *   de la lecture d'un chapitre : 404, jamais 403).
 */
final class EnregistrementsPourLeLecteur
{
    private const EN_COURS = [SeanceRecordingStatus::Recording, SeanceRecordingStatus::Uploading, SeanceRecordingStatus::Processing];

    public function __construct(
        private readonly LessonReadScope $lecons,
        private readonly DiffusionDesEnregistrements $diffusion,
    ) {}

    /**
     * @param  list<int>  $seanceIds  ids locaux
     * @return array<int, array{etat: string, lecon_id: int|null, chapitre_id: int|null, ouvert: bool|null}> par séance
     */
    public function de(array $seanceIds, User $lecteur, bool $apprenant): array
    {
        [$prets, $enCours] = $this->lus($seanceIds, $lecteur);
        $lisibles = $this->chapitresLisibles($prets, $lecteur);
        $motifs = $this->diffusion->motifsPour($lecteur, array_keys($lisibles));
        $ouverts = $apprenant ? $this->ouverts($lecteur, array_keys($lisibles)) : [];

        $parSeance = array_fill_keys(array_keys($enCours), ['etat' => 'en_preparation', 'lecon_id' => null, 'chapitre_id' => null, 'ouvert' => null]);
        foreach ($prets as $seanceId => $chapitre) {
            if (! isset($lisibles[$chapitre])) {
                unset($parSeance[$seanceId]);

                continue;
            }
            $parSeance[$seanceId] = isset($motifs[$chapitre])
                ? ['etat' => $motifs[$chapitre]->value, 'lecon_id' => null, 'chapitre_id' => null, 'ouvert' => null]
                : ['etat' => 'disponible', 'lecon_id' => $lisibles[$chapitre], 'chapitre_id' => $chapitre, 'ouvert' => $apprenant ? isset($ouverts[$chapitre]) : null];
        }

        return $parSeance;
    }

    /**
     * Par séance : le chapitre de son dernier enregistrement prêt, et les séances dont un enregistrement est en cours.
     *
     * @param  list<int>  $seanceIds
     * @return array{0: array<int, int>, 1: array<int, true>}
     */
    private function lus(array $seanceIds, User $lecteur): array
    {
        $prets = $enCours = [];
        if ($seanceIds === []) {
            return [$prets, $enCours];
        }
        $lignes = SeanceRecording::withoutGlobalScope('institution')
            ->where('institution_id', $lecteur->institution_id)
            ->whereIn('seance_id', $seanceIds)
            ->whereIn('status', [SeanceRecordingStatus::Ready, ...self::EN_COURS])
            ->orderBy('id')
            ->get(['id', 'seance_id', 'status', 'chapter_id']);
        foreach ($lignes as $ligne) {
            if ($ligne->status === SeanceRecordingStatus::Ready && is_int($ligne->chapter_id)) {
                $prets[$ligne->seance_id] = $ligne->chapter_id;
            } elseif ($ligne->status !== SeanceRecordingStatus::Ready) {
                $enCours[$ligne->seance_id] = true;
            }
        }

        return [$prets, array_diff_key($enCours, $prets)];
    }

    /**
     * Les chapitres existants dont la leçon se lit par ce compte, avec leur leçon.
     *
     * @param  array<int, int>  $prets
     * @return array<int, int> leçon par chapitre
     */
    private function chapitresLisibles(array $prets, User $lecteur): array
    {
        if ($prets === []) {
            return [];
        }
        $chapitres = Chapter::query()->withoutGlobalScope('institution')
            ->where('institution_id', $lecteur->institution_id)
            ->whereKey(array_values($prets))
            ->pluck('lesson_id', 'id')
            ->all();
        $lecons = Lesson::query()->whereKey(array_values(array_filter($chapitres, 'is_numeric')));
        $this->lecons->apply($lecons, $lecteur);
        $lues = array_flip(Entiers::de($lecons->pluck('id')->all()));

        $lisibles = [];
        foreach ($chapitres as $chapitre => $lecon) {
            if (is_numeric($lecon) && isset($lues[(int) $lecon])) {
                $lisibles[(int) $chapitre] = (int) $lecon;
            }
        }

        return $lisibles;
    }

    /**
     * @param  list<int>  $chapitres
     * @return array<int, true>
     */
    private function ouverts(User $eleve, array $chapitres): array
    {
        if ($chapitres === []) {
            return [];
        }

        return array_fill_keys(Entiers::de(DB::table('chapter_progress')
            ->where('user_id', $eleve->id)
            ->whereIn('chapter_id', $chapitres)
            ->pluck('chapter_id')
            ->all()), true);
    }
}
