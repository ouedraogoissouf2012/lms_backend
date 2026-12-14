<?php

declare(strict_types=1);

namespace App\Services\Seances\AutoClose;

use App\Enums\Role;
use App\Models\ESBTPAttendance;
use App\Models\Seance;
use App\Services\Visio\AttendanceLifecycleService;
use App\Services\Visio\Lifecycle\FinDeLaVisio;
use App\Support\Logging\CaughtExceptionLog;
use Carbon\Carbon;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * SeanceClosingService — extrait verbatim de
 * `AutoCloseEmptySeances::closeSeance()` + `determineEndTimestamp()`.
 *
 * Ferme une séance visio dans une transaction unique :
 *   1. Calcule le timestamp de fin selon la raison de fermeture
 *   2. Marque tous les participants encore "connected" comme déconnectés
 *      en calculant leur `duration_minutes`
 *   3. Termine la visio par le seul point qui écrit sa fin ({@see FinDeLaVisio}, #1888) : `terminee`,
 *      inactive, fin jamais avant le début.
 *
 * Toutes les écritures se font sous transaction : en cas d'erreur, on
 * rollback et on relance l'exception pour que le job Laravel applique
 * sa politique de retry / failure.
 *
 * @see PRODUCTION_STANDARDS.md §1.1 — Services ≤300 lignes
 * @see PRODUCTION_STANDARDS.md §1.6 D — DI strict
 * @see PRODUCTION_STANDARDS.md §1.6 S — Single Responsibility
 */
final class SeanceClosingService
{
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly LoggerInterface $logger,
        private readonly CaughtExceptionLog $journal,
        private readonly AttendanceLifecycleService $lifecycle,
        private readonly FinDeLaVisio $fin,
    ) {}

    /**
     * Ferme la séance donnée pour la raison fournie.
     *
     * @param  string  $reason  Une des raisons connues : `teacher_disconnected`,
     *                          `all_disconnected`, `no_participants`.
     *
     * @throws Throwable Toute exception est re-lancée après rollback pour
     *                   permettre le retry du job appelant.
     */
    public function close(Seance $seance, string $reason, Carbon $now): void
    {
        $this->db->beginTransaction();

        try {
            // Déterminer le timestamp de fin selon la raison
            $endTimestamp = $this->determineEndTimestamp($seance, $reason, $now);

            // Marquer tous les participants encore connectés comme déconnectés
            $stillConnected = ESBTPAttendance::where('seance_id', $seance->id)
                ->where('status', 'connected')
                ->get();

            // #1885 : par le seul point de sortie, qui ferme aussi l'intervalle de connexion.
            foreach ($stillConnected as $attendance) {
                $this->lifecycle->disconnect($attendance, $endTimestamp);
            }

            // #1888 : avant, le statut n'était pas posé, et la séance restait « active » pour toujours.
            $this->fin->terminer($seance, $endTimestamp);

            $this->db->commit();

            $this->logger->info('[AutoCloseEmptySeances] Séance fermée avec succès', [
                'seance_id' => $seance->id,
                'klassci_seance_id' => $seance->klassci_seance_id,
                'reason' => $reason,
                'started_at' => $seance->visio_started_at->toDateTimeString(),
                'ended_at' => $seance->visio_ended_at?->toDateTimeString(),
                'duration_minutes' => $seance->visio_ended_at === null ? null : $seance->visio_started_at->diffInMinutes($seance->visio_ended_at),
                'participants_disconnected' => $stillConnected->count(),
            ]);

        } catch (Throwable $e) {
            $this->db->rollBack();

            $this->journal->error('[AutoCloseEmptySeances] Erreur lors de la fermeture de la séance', $e, [
                'seance_id' => $seance->id,
                'reason' => $reason,
            ]);

            throw $e;
        }
    }

    /**
     * Détermine le timestamp de fin approprié selon la raison de fermeture.
     *
     *   - `teacher_disconnected` → `left_at` le plus récent de l'enseignant.
     *   - `all_disconnected`     → `left_at` le plus récent toutes présences confondues.
     *   - `no_participants` (et défaut) → `$now`.
     *
     * Seules comptent les sorties de CETTE visio (`left_at` ≥ son début, #1888) : une sortie d'une session antérieure
     * datait la fin avant le début.
     */
    private function determineEndTimestamp(Seance $seance, string $reason, Carbon $now): Carbon
    {
        switch ($reason) {
            case 'teacher_disconnected':
                // Utiliser le left_at de l'enseignant
                $teacher = $this->sortiesDeLaVisio($seance)
                    ->whereHas('user', function ($query) {
                        $query->whereIn('role', Role::Enseignant->aliases());
                    })
                    ->orderBy('left_at', 'desc')
                    ->first();

                return $teacher && $teacher->left_at ? $teacher->left_at : $now;

            case 'all_disconnected':
                // Utiliser le dernier left_at
                $lastLeftAt = $this->sortiesDeLaVisio($seance)
                    ->where('is_observer', false)
                    ->max('left_at');

                return $lastLeftAt ? Carbon::parse($lastLeftAt) : $now;

            case 'no_participants':
            default:
                // Utiliser maintenant
                return $now;
        }
    }

    /**
     * Les sorties de la visio en cours : celles d'après son début.
     *
     * @return Builder<ESBTPAttendance>
     */
    private function sortiesDeLaVisio(Seance $seance): Builder
    {
        return ESBTPAttendance::where('seance_id', $seance->id)
            ->whereNotNull('left_at')
            ->where('left_at', '>=', $seance->visio_started_at);
    }
}
