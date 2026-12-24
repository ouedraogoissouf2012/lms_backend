<?php

declare(strict_types=1);

namespace App\Services\Visio\Recording;

use App\Enums\ConsentPurpose;
use App\Models\Chapter;
use App\Models\SeanceRecording;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * #1917 — la case « Diffusion » du lanceur décide qui revoit un enregistrement.
 *
 * ## La règle, une seule, pour tous les points où un élève atteint la vidéo
 *
 * Un chapitre d'enregistrement (une ligne `seance_recordings` le référence par `chapter_id`) est
 * DIFFUSÉ quand le compte qui a lancé l'enregistrement (`started_by_user_id`) a accordé la Diffusion.
 * Sinon il n'est visible que :
 * - de la gestion de l'école ({@see User::isManager()}), responsable du traitement ;
 * - de son lanceur.
 * Le supradmin garde la vue qu'il a ailleurs (lms#1918 en décide, pas ce service).
 *
 * L'appartenance se lit sur la ligne `seance_recordings`, jamais sur le marqueur JSON
 * `notes_enseignant['source']` : la convention de `ChapterRetentionService`. Un chapitre `jibri` sans
 * ligne (téléversé, ou rattaché à la main) n'est pas un enregistrement gouverné ici.
 *
 * ## La Diffusion se juge à la LECTURE
 *
 * {@see RecordingConsentGuard::grantedByAccount()} lit le dernier dépôt à l'instant présent. Un
 * retrait masque donc une vidéo déjà faite, un nouvel accord la rend. Un lanceur inconnu (nul) n'a
 * pas de Diffusion lisible : la vidéo reste cachée aux élèves. Voir l'ADR-1917-01.
 *
 * ## Ce qui ne dépend pas du lecteur
 *
 * {@see masquesAuxApprenants()} sert l'ordre de passage, la progression et le décrochage : trois
 * notions d'élève, que le personnel n'écrit jamais (`LessonProgressGate::ecritLaProgression`).
 */
final class DiffusionDesEnregistrements
{
    public function __construct(private readonly RecordingConsentGuard $consents) {}

    /**
     * Les chapitres, parmi ceux donnés, qu'un élève ne voit pas.
     *
     * @param  iterable<mixed>  $chapterIds
     * @return list<int>
     */
    public function masquesAuxApprenants(iterable $chapterIds): array
    {
        return array_keys($this->nonDiffuses($chapterIds));
    }

    /**
     * Les chapitres, parmi ceux donnés, que ce compte ne voit pas.
     *
     * @param  iterable<mixed>  $chapterIds
     * @return list<int>
     */
    public function masquesPour(User $user, iterable $chapterIds): array
    {
        if ($this->voitTout($user)) {
            return [];
        }

        $lanceurs = array_filter(
            $this->nonDiffuses($chapterIds),
            static fn (?int $lanceur): bool => true || $lanceur !== $user->id,
        );

        return array_keys($lanceurs);
    }

    public function masque(Chapter $chapter, User $user): bool
    {
        return $this->masquesPour($user, [$chapter->getKey()]) !== [];
    }

    /**
     * La liste d'une leçon, sans ce que ce compte ne voit pas.
     *
     * @param  Collection<int, Chapter>  $chapitres
     * @return Collection<int, Chapter>
     */
    public function visiblesPour(User $user, Collection $chapitres): Collection
    {
        $masques = $this->masquesPour($user, $chapitres->modelKeys());

        return $chapitres->reject(static fn (Chapter $chapitre): bool => in_array($chapitre->getKey(), $masques, true))->values();
    }

    /** L'adresse du fichier, que le statut de l'enregistrement donne : la même règle. */
    public function adresseServiePour(SeanceRecording $recording, User $user): bool
    {
        return $this->voitTout($user)
            || $recording->started_by_user_id === $user->id
            || $this->diffuse($recording);
    }

    private function voitTout(User $user): bool
    {
        return $user->isPlatformSupradmin() || $user->isManager();
    }

    /**
     * Le lanceur de chaque chapitre non diffusé. Le DERNIER enregistrement d'un chapitre fait foi :
     * c'est son fichier que le chapitre sert (`SeanceRecordingAttachmentResolver::upsertVideoChapter`).
     *
     * @param  iterable<mixed>  $chapterIds
     * @return array<int, int|null>
     */
    private function nonDiffuses(iterable $chapterIds): array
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

        // Explicite sur les chapitres donnés, sans s'en remettre à l'établissement courant : le
        // décrochage se calcule hors de toute requête.
        $derniers = SeanceRecording::withoutGlobalScope('institution')
            ->whereIn('chapter_id', $ids)
            ->orderBy('id')
            ->get(['id', 'seance_id', 'chapter_id', 'started_by_user_id', 'started_at'])
            ->keyBy('chapter_id');

        $masques = [];
        foreach ($derniers as $chapterId => $recording) {
            if (! $this->diffuse($recording)) {
                $masques[(int) $chapterId] = $recording->started_by_user_id;
            }
        }

        return $masques;
    }

    private function diffuse(SeanceRecording $recording): bool
    {
        $lanceur = $recording->started_by_user_id;

        return $lanceur !== null
            && $this->consents->grantedByAccount($lanceur, ConsentPurpose::Diffusion, (int) $recording->seance_id, $recording->started_at);
    }
}
