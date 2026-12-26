<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\MissingKlassciTokenException;
use App\Http\Controllers\API\LMS\LMSAttendancesController;
use App\Http\Controllers\API\LMS\LMSSeanceDetailsController;
use App\Http\Controllers\API\LMS\LMSVisioParticipantController;
use App\Models\User;
use App\Services\Seances\KlassciSeanceLookupService;
use App\Services\Seances\SeanceDetailReader;
use App\Services\Seances\SeanceVisioEnricher;
use Psr\Log\LoggerInterface;

/**
 * SeanceDetailQueryService — single-séance query orchestrator.
 *
 * Extracted from the legacy `SeanceQueryService` (491 lines, §1.1 violation) and
 * the inline `seanceParticipants` block of `LMSSeancesQueryController` (922 lines,
 * §5 violation) during split-1.
 *
 * ## Responsibility (SRP)
 *
 * Queries scoped to **ONE specific séance**:
 *   - `getSeanceDetailsArray()` — full details payload (seance + visio + participants).
 *   - `getProgrammation()` — convenience accessor for the programmation block.
 *
 * Listing queries (upcoming, my-teaching, my-classes) live in
 * `SeancesListQueryService`. History queries live in `SeancesHistoryQueryService`.
 *
 * ## Architecture
 *
 * This service is intentionally thin (≤300 lines) and delegates to two helpers:
 *   - `KlassciSeanceLookupService` — KLASSCI API role-aware single-séance lookup.
 *   - `SeanceVisioEnricher` — local-DB fallback + visio enrichment + participants.
 *
 * ## Contract
 *
 * - Successful resolution → returns an associative array.
 * - Séance not found → returns `null` (caller renders 404).
 * - Missing KLASSCI token on user → throws `RuntimeException` (caller renders 401).
 * - Unexpected errors propagate up (caller logs and renders 500).
 *
 * @see LMSSeanceDetailsController (route handler)
 * @see LMSVisioParticipantController (consumes getSeanceDetailsArray)
 * @see LMSAttendancesController (consumes getSeanceDetailsArray)
 */
final class SeanceDetailQueryService implements SeanceDetailReader
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly KlassciSeanceLookupService $klassciLookup,
        private readonly SeanceVisioEnricher $visioEnricher,
        private readonly Seances\SeanceHoraireResolver $horaire,
    ) {}

    /** Source KLASSCI du détail : {@see getSeanceDetailsArray()}, inchangé, sans marque. */
    public function detailFor(int $seanceId, User $user): ?array
    {
        $data = $this->getSeanceDetailsArray($seanceId, $user);

        return $data === null ? null : ['data' => $data, 'meta' => []];
    }

    /**
     * Returns the structured seance details array for an authenticated user.
     *
     * The return shape mirrors the legacy `seanceDetails()` `data` payload to
     * preserve the HTTP contract when callers wrap it as JSON.
     *
     * @return array{seance: array<string, mixed>, visio: array<string, mixed>, participants?: array<string, mixed>}|null
     *
     * @throws MissingKlassciTokenException If the user has no `klassci_token`.
     */
    public function getSeanceDetailsArray(int $seanceId, User $user): ?array
    {
        $klassciToken = $user->klassci_token;

        if (! $klassciToken) {
            throw MissingKlassciTokenException::forUser($user->id);
        }

        $this->logger->info('Récupération détails séance', ['seance_id' => $seanceId]);

        // 1. Récupérer la séance depuis KLASSCI selon le rôle
        [$seance, $matiereInfo] = $this->klassciLookup->lookup($seanceId, $user, $klassciToken);

        // 2. Si la séance n'a pas été trouvée via l'API KLASSCI, essayer la BDD locale
        if (! $seance) {
            $fallback = $this->visioEnricher->loadFromLocalDbFallback($seanceId, $user);
            if ($fallback === null) {
                return null; // 404
            }
            [$seance, $matiereInfo] = $fallback;
        }
        // #913 : KLASSCI ne connaît pas la séance facultative ; la ligne lue en repli non plus.
        $seance['facultative'] = false;

        // 3. Duree AFFICHEE et fenetre d'OUVERTURE : deux questions distinctes,
        //    deleguees a un collaborateur dedie (#870).
        /** @var array<string, mixed> $programmation */
        $programmation = is_array($seance['programmation'] ?? null) ? $seance['programmation'] : [];

        $seance['duree_minutes'] = $this->horaire->dureeMinutes($programmation);
        [$heureDebut, $heureFin] = $this->horaire->fenetreOuverture($programmation);

        // 4. Enrichir avec données visio depuis BDD locale
        $visioData = $this->visioEnricher->enrichWithVisioData($seance, $seanceId);

        // 5. Construire la fenêtre temporelle de la visio
        $seance['visio_window'] = $this->visioEnricher->buildVisioWindow($heureDebut, $heureFin, $seance, $visioData);

        // 6. Récupérer les participants (teacher + students)
        $teacher = $seance['enseignant'] ?? null;
        $classeId = $seance['classe']['id'] ?? null;
        $students = $this->visioEnricher->resolveParticipants($classeId, $klassciToken, $visioData);

        // 7. Ajouter la matière à la séance si disponible
        if ($matiereInfo) {
            $seance['matiere'] = [
                'id' => $matiereInfo['id'],
                'nom' => $matiereInfo['nom'] ?? $matiereInfo['libelle'] ?? 'N/A',
                'code' => $matiereInfo['code'] ?? null,
            ];
        }

        // 8. Préparer la réponse
        $response = [
            'seance' => self::sansInvitationLue($seance),
            'visio' => $this->visio($seance),
        ];

        // 9. Les participants sont visibles QUE pour les enseignants et coordinateurs
        if ($user->isStaff()) {
            $response['participants'] = [
                'teacher' => $teacher,
                'students' => $students,
                'total' => 1 + count($students),
            ];
        }

        return $response;
    }

    /**
     * Returns the `programmation` block (heure_debut, heure_fin, salle) of a seance,
     * or null if unavailable.
     *
     * Used by callers that need timestamp calculations without the full details
     * payload (e.g. attendance status, late-arrival detection).
     *
     * @return array<string, mixed>|null
     *
     * @throws MissingKlassciTokenException If the user has no `klassci_token`.
     */
    public function getProgrammation(int $seanceId, User $user): ?array
    {
        $details = $this->getSeanceDetailsArray($seanceId, $user);
        if ($details === null) {
            return null;
        }

        $programmation = $details['seance']['programmation'] ?? null;

        return is_array($programmation) ? $programmation : null;
    }

    /**
     * #1941 : `enseignant.activation_en_attente` est présent dès que `enseignant` est un objet, et
     * vaut `null` dans une école KLASSCI : l'invitation s'y gère dans KLASSCI. Un seul point pour
     * la séance que KLASSCI rend et pour celle que décrit la ligne locale (repli).
     *
     * @param  array<string, mixed>  $seance
     * @return array<string, mixed>
     */
    private static function sansInvitationLue(array $seance): array
    {
        $enseignant = $seance['enseignant'] ?? null;
        if (is_array($enseignant)) {
            $seance['enseignant'] = array_merge($enseignant, ['activation_en_attente' => null]);
        }

        return $seance;
    }

    /**
     * Le bloc `visio` du détail ; `presences_arretees` (#1888) dit si « Démarrer » serait refusé.
     *
     * @param  array<string, mixed>  $seance
     * @return array<string, mixed>
     */
    private function visio(array $seance): array
    {
        return [
            'enabled' => $seance['visio_enabled'],
            'type' => $seance['visio_type'],
            'room_id' => $seance['visio_room_id'],
            'status' => $seance['visio_status'],
            'presences_arretees' => $seance['visio_presences_arretees'],
            'window' => $seance['visio_window'],
        ];
    }
}
