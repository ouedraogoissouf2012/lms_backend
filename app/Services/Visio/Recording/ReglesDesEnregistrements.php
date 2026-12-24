<?php

declare(strict_types=1);

namespace App\Services\Visio\Recording;

use App\Enums\ConsentPurpose;
use App\Models\SeanceRecording;
use Illuminate\Support\Facades\DB;

/**
 * #1917 — lit, pour des chapitres d'enregistrement, la règle que les consentements de leur lanceur
 * permettent ({@see RegleDEnregistrement}).
 *
 * Un chapitre est un enregistrement quand une ligne `seance_recordings` le référence (`chapter_id`),
 * la convention de `ChapterRetentionService`. Le DERNIER enregistrement d'un chapitre fait foi : c'est
 * son fichier que le chapitre sert (`SeanceRecordingAttachmentResolver::upsertVideoChapter`).
 *
 * Les consentements du lanceur, et ceux des apprenants entendus pendant l'enregistrement
 * (`seance_recording_intervenants`, PR-3), se lisent à l'instant présent
 * ({@see RecordingConsentGuard::grantedByAccount()}) : un retrait agit sur les vidéos déjà faites. Toutes les lectures sont explicites sur les chapitres
 * donnés : la règle se lit aussi hors de toute requête (le décrochage).
 */
final class ReglesDesEnregistrements
{
    public function __construct(private readonly RecordingConsentGuard $consents) {}

    /**
     * @param  iterable<mixed>  $chapterIds
     * @return array<int, RegleDEnregistrement> par chapitre ; un chapitre absent n'est pas un enregistrement
     */
    public function des(iterable $chapterIds): array
    {
        $ids = [];
        foreach ($chapterIds as $id) {
            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $derniers = SeanceRecording::withoutGlobalScope('institution')
            ->whereIn('chapter_id', $ids)
            ->orderBy('id')
            ->get(['id', 'seance_id', 'chapter_id', 'lesson_id', 'started_by_user_id', 'started_at'])
            ->keyBy('chapter_id');
        if ($derniers->isEmpty()) {
            return [];
        }
        $classes = DB::table('chapters')->join('lessons', 'lessons.id', '=', 'chapters.lesson_id')
            ->whereIn('chapters.id', $ids)
            ->pluck('lessons.classe_id', 'chapters.id')
            ->all();

        $regles = [];
        foreach ($derniers as $chapterId => $recording) {
            $regles[(int) $chapterId] = $this->regle($recording, self::entier($classes[$chapterId] ?? null));
        }

        return $regles;
    }

    /** La règle d'un enregistrement, pour l'adresse que son statut donne. */
    public function de(SeanceRecording $recording): RegleDEnregistrement
    {
        $classe = $recording->lesson_id === null
            ? null
            : DB::table('lessons')->where('id', $recording->lesson_id)->value('classe_id');

        return $this->regle($recording, self::entier($classe));
    }

    private function regle(SeanceRecording $recording, ?int $classeId): RegleDEnregistrement
    {
        $lanceur = $recording->started_by_user_id;
        // Le lanceur ET chaque apprenant entendu (PR-3) : le retrait de l'un d'eux suffit.
        $comptes = $lanceur === null ? [] : [$lanceur, ...$this->intervenants($recording)];
        $diffuse = $comptes !== [] && $this->tousAccordent(array_slice($comptes, 0, 1), ConsentPurpose::Diffusion, $recording);

        return new RegleDEnregistrement(
            lanceur: $lanceur,
            diffuse: $diffuse,
            // Sans Diffusion, la Réutilisation n'ouvre rien : elle n'est pas lue.
            reutilisable: $diffuse && $this->tousAccordent($comptes, ConsentPurpose::Reutilisation, $recording),
            classeId: $classeId,
            jourDuCours: $this->jourDuCours($recording),
        );
    }

    /** @param  list<int>  $comptes */
    private function tousAccordent(array $comptes, ConsentPurpose $finalite, SeanceRecording $recording): bool
    {
        foreach ($comptes as $compte) {
            if (! $this->consents->grantedByAccount($compte, $finalite, (int) $recording->seance_id)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Les apprenants entendus dans cet enregistrement ({@see IntervenantsDeLEnregistrement}).
     *
     * @return list<int>
     */
    private function intervenants(SeanceRecording $recording): array
    {
        $comptes = [];
        foreach (DB::table('seance_recording_intervenants')->where('seance_recording_id', $recording->id)->pluck('user_id') as $compte) {
            if (is_numeric($compte)) {
                $comptes[] = (int) $compte;
            }
        }

        return $comptes;
    }

    /** Le jour prévu de la séance ; à défaut, celui du démarrage de l'enregistrement. */
    private function jourDuCours(SeanceRecording $recording): ?string
    {
        $prevu = DB::table('seances')->where('id', $recording->seance_id)->value('date_seance');
        if (is_string($prevu) && strlen($prevu) >= 10) {
            return substr($prevu, 0, 10);
        }

        return $recording->started_at?->toDateString();
    }

    private static function entier(mixed $valeur): ?int
    {
        return is_numeric($valeur) ? (int) $valeur : null;
    }
}
