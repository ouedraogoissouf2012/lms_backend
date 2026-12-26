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
 * ({@see RecordingConsentGuard::grantedByAccounts()}) : un retrait agit sur les vidéos déjà faites.
 * Toutes les lectures sont explicites sur les chapitres donnés : la règle se lit aussi hors de toute
 * requête (le décrochage).
 *
 * ## En lot (frontend_lms#913, F1)
 *
 * Quel que soit le nombre d'enregistrements, une lecture des apprenants entendus, une des jours de
 * séance et une des consentements (comptes × séances × Diffusion et Réutilisation). Avant, chaque
 * enregistrement ajoutait les siennes, et une lecture des consentements par compte et par finalité.
 */
final class ReglesDesEnregistrements
{
    /** Les finalités que la règle lit : la Diffusion, puis la Réutilisation qu'elle ouvre. */
    private const FINALITES = [ConsentPurpose::Diffusion, ConsentPurpose::Reutilisation];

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

        $parEnregistrement = [];
        foreach ($derniers as $chapterId => $recording) {
            $parEnregistrement[$recording->id] = self::entier($classes[$chapterId] ?? null);
        }
        $regles = $this->lire(array_values($derniers->all()), $parEnregistrement);

        $parChapitre = [];
        foreach ($derniers as $chapterId => $recording) {
            $parChapitre[(int) $chapterId] = $regles[$recording->id];
        }

        return $parChapitre;
    }

    /** La règle d'un enregistrement, pour l'adresse que son statut donne. */
    public function de(SeanceRecording $recording): RegleDEnregistrement
    {
        $classe = $recording->lesson_id === null
            ? null
            : DB::table('lessons')->where('id', $recording->lesson_id)->value('classe_id');

        return $this->lire([$recording], [$recording->id => self::entier($classe)])[$recording->id];
    }

    /**
     * Le lanceur ET chaque apprenant entendu (PR-3) doivent accorder : le retrait de l'un d'eux suffit.
     * Sans Diffusion, la Réutilisation n'ouvre rien.
     *
     * @param  list<SeanceRecording>  $recordings
     * @param  array<int, int|null>  $classes  par enregistrement
     * @return array<int, RegleDEnregistrement> par enregistrement
     */
    private function lire(array $recordings, array $classes): array
    {
        $comptes = $this->comptesQuiDoiventAccorder($recordings);
        $jours = $this->joursPrevus($recordings);
        $consents = $this->consents->grantedByAccounts(
            array_values(array_unique(array_merge([], ...array_values($comptes)))),
            self::FINALITES,
            self::seances($recordings),
        );

        $regles = [];
        foreach ($recordings as $recording) {
            $seance = (int) $recording->seance_id;
            $doivent = $comptes[$recording->id];
            $diffuse = $doivent !== [] && self::tousAccordent($consents, $doivent, ConsentPurpose::Diffusion, $seance);
            $regles[$recording->id] = new RegleDEnregistrement(
                lanceur: $recording->started_by_user_id,
                diffuse: $diffuse,
                reutilisable: $diffuse && self::tousAccordent($consents, $doivent, ConsentPurpose::Reutilisation, $seance),
                classeId: $classes[$recording->id] ?? null,
                // Le jour prévu de la séance ; à défaut, celui du démarrage de l'enregistrement.
                jourDuCours: $jours[$seance] ?? $recording->started_at?->toDateString(),
            );
        }

        return $regles;
    }

    /** @param  list<int>  $comptes */
    private static function tousAccordent(ConsentementsLus $consents, array $comptes, ConsentPurpose $finalite, int $seance): bool
    {
        foreach ($comptes as $compte) {
            if (! $consents->accorde($compte, $finalite, $seance)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Par enregistrement, le lanceur puis les apprenants entendus ({@see IntervenantsDeLEnregistrement}),
     * lus en une requête. Un lanceur inconnu : personne, et rien n'est diffusé.
     *
     * @param  list<SeanceRecording>  $recordings
     * @return array<int, list<int>>
     */
    private function comptesQuiDoiventAccorder(array $recordings): array
    {
        $entendus = [];
        $lignes = DB::table('seance_recording_intervenants')
            ->whereIn('seance_recording_id', array_map(static fn (SeanceRecording $r): int => $r->id, $recordings))
            ->get(['seance_recording_id', 'user_id']);
        foreach ($lignes as $ligne) {
            if (is_numeric($ligne->seance_recording_id) && is_numeric($ligne->user_id)) {
                $entendus[(int) $ligne->seance_recording_id][] = (int) $ligne->user_id;
            }
        }

        $comptes = [];
        foreach ($recordings as $recording) {
            $lanceur = $recording->started_by_user_id;
            $comptes[$recording->id] = $lanceur === null ? [] : [$lanceur, ...($entendus[$recording->id] ?? [])];
        }

        return $comptes;
    }

    /**
     * Le jour prévu (`Y-m-d`) de chaque séance qui en a un, lu en une requête.
     *
     * @param  list<SeanceRecording>  $recordings
     * @return array<int, string>
     */
    private function joursPrevus(array $recordings): array
    {
        $jours = [];
        // FALSIFICATION (a revertir) : une lecture du jour par enregistrement, le N+1 d'avant F1.
        foreach ($recordings as $recording) {
            $prevu = DB::table('seances')->where('id', $recording->seance_id)->value('date_seance');
            if (is_string($prevu) && strlen($prevu) >= 10) {
                $jours[(int) $recording->seance_id] = substr($prevu, 0, 10);
            }
        }

        return $jours;
    }

    /**
     * @param  list<SeanceRecording>  $recordings
     * @return list<int>
     */
    private static function seances(array $recordings): array
    {
        return array_values(array_unique(array_map(static fn (SeanceRecording $r): int => (int) $r->seance_id, $recordings)));
    }

    private static function entier(mixed $valeur): ?int
    {
        return is_numeric($valeur) ? (int) $valeur : null;
    }
}
