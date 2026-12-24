<?php

declare(strict_types=1);

namespace App\Services\Chapter;

use App\Http\Requests\ReorderChaptersRequest;
use App\Http\Requests\StoreChapterRequest;
use App\Http\Requests\UpdateChapterRequest;
use App\Models\Chapter;
use App\Models\Lesson;
use App\Models\User;
use App\Services\Visio\Recording\DiffusionDesEnregistrements;
use App\Services\Visio\Recording\RecordingVideoService;
use App\Support\Logging\CaughtExceptionLog;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * CRUD chapitres. Lectures étudiant filtrées par classe (#621 / #482).
 *
 * La mise à la corbeille et la restauration N'habitent PAS ici : elles forment
 * un cycle de vie propre, porté par {@see ChapterTrashService} (#689).
 *
 * @see PRODUCTION_STANDARDS.md §1.1 — Services ≤300 lignes
 */
final class ChapterCrudService
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ChapterReadGate $reads,
        private readonly CaughtExceptionLog $journal,
        private readonly RecordingVideoService $videos,
        private readonly DiffusionDesEnregistrements $diffusion,
    ) {}

    /**
     * Liste des chapitres d'une leçon (ordered scope).
     *
     * @return array{status:int, payload: array<string, mixed>}
     */
    public function listByLesson(int $lessonId, User $user): array
    {
        try {
            // `find` et non `findOrFail` : une leçon absente, ou d'une autre école (masquée
            // par la portée de l'établissement), est le même 404 qu'une leçon illisible.
            // L'exception tombait dans le `catch` ci-dessous, et rendait 500 (#1095).
            $lesson = Lesson::find($lessonId);
            if ($lesson === null) {
                return $this->notFound('Chapitres introuvables');
            }
            $refus = $this->reads->lectureLecon($lesson, $user)->refus('Chapitres introuvables');
            if ($refus !== null) {
                return LectureDeLecon::enReponse($refus);
            }
            // #1917 : sans les enregistrements que la Diffusion et la Réutilisation cachent à ce lecteur.
            $chapters = $this->diffusion->visiblesPour($user, $lesson->chapters()->ordered()->get());

            return [
                'status' => 200,
                'payload' => [
                    'success' => true,
                    'data' => $chapters,
                    'message' => 'Chapitres récupérés',
                ],
            ];
        } catch (Throwable $e) {
            $this->journal->error('Erreur récupération chapitres', $e, [
                'lesson_id' => $lessonId,
            ]);

            return [
                'status' => 500,
                'payload' => [
                    'success' => false,
                    'message' => 'Une erreur est survenue.',
                ],
            ];
        }
    }

    /**
     * Détails d'un chapitre avec sa leçon parente.
     *
     * @return array{status:int, payload: array<string, mixed>}
     */
    public function show(int $id, User $user): array
    {
        try {
            $chapter = Chapter::with('lesson')->findOrFail($id);
            $refus = $this->reads->lecture($chapter, $user)->refus('Chapitre non trouvé');
            if ($refus !== null) {
                return LectureDeLecon::enReponse($refus);
            }

            return [
                'status' => 200,
                'payload' => [
                    'success' => true,
                    'data' => $chapter,
                ],
            ];
        } catch (Throwable $e) {
            return $this->notFound('Chapitre non trouvé');
        }
    }

    /** @return array{status:int, payload: array<string, mixed>} */
    private function notFound(string $message): array
    {
        return [
            'status' => 404,
            'payload' => [
                'success' => false,
                'message' => $message,
            ],
        ];
    }

    /**
     * Crée un nouveau chapitre pour une leçon.
     *
     * Mappe les champs français du request vers les colonnes anglaises
     * du modèle. Si `ordre` n'est pas fourni, place le chapitre en fin
     * de liste (max(order) + 1).
     *
     * @return array{status:int, payload: array<string, mixed>}
     */
    public function create(StoreChapterRequest $request, int $lessonId, ?int $authUserId): array
    {
        try {
            $lesson = Lesson::findOrFail($lessonId);

            $validated = $request->validated();

            $data = [
                'title' => $validated['titre'] ?? null,
                'description' => $validated['description'] ?? null,
                'lesson_id' => $lessonId,
                'matiere_id' => $lesson->matiere_id,
                'enseignant_id' => $authUserId,
                // Scope tenant explicite hérité de la leçon parente (défense
                // en profondeur, fix E2E #211 flow 2).
                'institution_id' => $lesson->institution_id,
            ];

            if (isset($validated['type_contenu'])) {
                $data['content_type'] = $validated['type_contenu'];
            }

            // Corps du chapitre (clés EN = colonnes du modèle) : texte/markdown,
            // lien vidéo, lien externe, autoplay. Sans ça, un chapitre créé via
            // l'API restait vide (seul l'upload de fichier était persisté).
            foreach (['content', 'video_url', 'external_link', 'autoplay_video'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $data[$field] = $validated[$field];
                }
            }

            if (isset($validated['ordre']) && $validated['ordre'] !== null) {
                $data['order'] = (int) $validated['ordre'];
            } else {
                $maxOrder = $lesson->chapters()->max('order') ?? 0;
                $data['order'] = $maxOrder + 1;
            }

            $chapter = Chapter::create($data);

            $this->logger->info('Chapitre créé', [
                'chapter_id' => $chapter->id,
                'lesson_id' => $lessonId,
            ]);

            return [
                'status' => 201,
                'payload' => [
                    'success' => true,
                    'data' => $chapter->load('lesson'),
                    'message' => 'Chapitre créé avec succès',
                ],
            ];
        } catch (Throwable $e) {
            $this->journal->error('Erreur création chapitre', $e, [
                'lesson_id' => $lessonId,
            ]);

            return [
                'status' => 500,
                'payload' => [
                    'success' => false,
                    'message' => 'Une erreur est survenue.',
                ],
            ];
        }
    }

    /**
     * Met à jour un chapitre.
     *
     * @return array{status:int, payload: array<string, mixed>}
     */
    public function update(UpdateChapterRequest $request, int $id): array
    {
        try {
            $chapter = Chapter::findOrFail($id);
            $chapter->update($this->champsModifiables($chapter, $request->validated()));

            $this->logger->info('Chapitre mis à jour', ['chapter_id' => $id]);

            return [
                'status' => 200,
                'payload' => [
                    'success' => true,
                    'data' => $chapter->fresh(),
                    'message' => 'Chapitre mis à jour',
                ],
            ];
        } catch (Throwable $e) {
            $this->journal->error('Erreur mise à jour chapitre', $e, [
                'chapter_id' => $id,
            ]);

            return [
                'status' => 500,
                'payload' => [
                    'success' => false,
                    'message' => 'Une erreur est survenue.',
                ],
            ];
        }
    }

    /**
     * #1287 — le chemin d'une vidéo INTERNE n'appartient qu'au serveur.
     *
     * Le front renvoie à chaque enregistrement le `video_url` qu'il a lu : pour une vidéo
     * interne, l'URL SIGNÉE, valable quelques heures. L'écrire remplaçait le chemin du
     * disque privé, et la vidéo était perdue. Le champ est donc ignoré pour une vidéo
     * interne, quelle que soit sa valeur : aucune comparaison avec une URL signée, qui
     * expire et varie. Le téléversement et l'enregistrement de séance restent ses seuls
     * écrivains.
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, mixed>
     */
    private function champsModifiables(Chapter $chapter, array $donnees): array
    {
        if (! array_key_exists('video_url', $donnees) || ! $this->videos->estUnDeNosFichiers($chapter)) {
            return $donnees;
        }

        $this->logger->info('Lien vidéo ignoré : la vidéo du chapitre est interne', ['chapter_id' => $chapter->id]);
        unset($donnees['video_url']);

        return $donnees;
    }

    /**
     * Réorganise l'ordre des chapitres d'une leçon (drag & drop).
     *
     * @return array{status:int, payload: array<string, mixed>}
     */
    public function reorder(ReorderChaptersRequest $request, int $lessonId): array
    {
        try {
            $chapters = $request->validated()['chapters'];
            foreach ($chapters as $chapterData) {
                Chapter::where('id', $chapterData['id'])
                    ->where('lesson_id', $lessonId)
                    ->update(['order' => $chapterData['order']]);
            }

            $this->logger->info('Chapitres réorganisés', [
                'lesson_id' => $lessonId,
                'count' => count($chapters),
            ]);

            return [
                'status' => 200,
                'payload' => [
                    'success' => true,
                    'message' => 'Ordre des chapitres mis à jour',
                ],
            ];
        } catch (Throwable $e) {
            $this->journal->error('Erreur réorganisation chapitres', $e, [
                'lesson_id' => $lessonId,
            ]);

            return [
                'status' => 500,
                'payload' => [
                    'success' => false,
                    'message' => 'Une erreur est survenue.',
                ],
            ];
        }
    }
}
