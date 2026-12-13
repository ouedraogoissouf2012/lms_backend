<?php

namespace App\Jobs;

use App\Models\ESBTPAttendance;
use App\Services\Visio\AttendanceLifecycleService;
use App\Support\Logging\CaughtExceptionLog;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Psr\Log\LoggerInterface;

class DetectDisconnectedParticipants implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Nombre max de tentatives — time-sensitive, échec rapide acceptable. */
    public int $tries = 2;

    /** Timeout par tentative en secondes — détection courte. */
    public int $timeout = 60;

    /** Backoff minimal — job temps-réel. */
    public int $backoff = 30;

    /**
     * Durée d'inactivité avant de considérer un participant comme déconnecté (en minutes)
     */
    private const INACTIVITY_THRESHOLD_MINUTES = 5;

    /**
     * Execute the job.
     *
     * Détecte les participants qui n'ont pas envoyé de heartbeat depuis INACTIVITY_THRESHOLD
     * et les marque automatiquement comme déconnectés.
     *
     * #1885 : chaque déconnexion passe par le seul point de sortie, {@see AttendanceLifecycleService::disconnect()},
     * qui ferme aussi l'intervalle de connexion. La durée et l'heure de sortie restent celles d'avant (dernier
     * signal ; sans signal, l'arrivée et une durée nulle, #1886).
     */
    public function handle(LoggerInterface $logger, AttendanceLifecycleService $lifecycle): void
    {
        $now = Carbon::now();
        $disconnectedCount = 0;

        $logger->info('[DetectDisconnectedParticipants] Démarrage du job');

        // Récupérer tous les participants marqués 'connected'
        $participantsConnectes = ESBTPAttendance::where('status', 'connected')
            ->whereNotNull('last_seen_at') // Doit avoir au moins un heartbeat
            ->get();

        $logger->info('[DetectDisconnectedParticipants] Participants à vérifier', [
            'count' => $participantsConnectes->count(),
        ]);

        foreach ($participantsConnectes as $attendance) {
            // Vérifier si le dernier heartbeat est trop ancien
            $minutesSinceLastSeen = abs($now->diffInMinutes($attendance->last_seen_at));

            if ($minutesSinceLastSeen >= self::INACTIVITY_THRESHOLD_MINUTES) {
                // Le dernier heartbeat comme heure de déconnexion.
                $lifecycle->disconnect($attendance, $attendance->last_seen_at);

                $disconnectedCount++;

                $logger->info('[DetectDisconnectedParticipants] Participant déconnecté (inactivité)', [
                    'user_id' => $attendance->user_id,
                    'seance_id' => $attendance->seance_id,
                    'last_seen_at' => $attendance->last_seen_at->format('Y-m-d H:i:s'),
                    'minutes_inactif' => $minutesSinceLastSeen,
                    'duration_minutes' => $attendance->duration_minutes,
                ]);
            }
        }

        // Gérer aussi les participants 'connected' sans last_seen_at
        // (cas où l'étudiant a rejoint mais n'a jamais envoyé de heartbeat)
        $participantsSansHeartbeat = ESBTPAttendance::where('status', 'connected')
            ->whereNull('last_seen_at')
            ->get();

        foreach ($participantsSansHeartbeat as $attendance) {
            // Si joined_at > INACTIVITY_THRESHOLD, marquer comme déconnecté
            // L'arrivée est lue UNE fois : `disconnect()` modifie la ligne, son type n'est plus garanti après l'appel.
            $arrivee = $attendance->joined_at;
            if ($arrivee !== null) {
                $minutesSinceJoined = abs($now->diffInMinutes($arrivee));

                if ($minutesSinceJoined >= self::INACTIVITY_THRESHOLD_MINUTES) {
                    // Déconnecté à son arrivée, durée nulle : pas de participation réelle mesurée (#1886).
                    $lifecycle->disconnect($attendance, $arrivee);

                    $disconnectedCount++;

                    $logger->info('[DetectDisconnectedParticipants] Participant déconnecté (sans heartbeat)', [
                        'user_id' => $attendance->user_id,
                        'seance_id' => $attendance->seance_id,
                        'joined_at' => $arrivee->format('Y-m-d H:i:s'),
                        'minutes_depuis_join' => $minutesSinceJoined,
                    ]);
                }
            }
        }

        $logger->info('[DetectDisconnectedParticipants] Job terminé', [
            'participants_deconnectes' => $disconnectedCount,
        ]);
    }

    /**
     * Handle a job failure.
     */
    public function failed(\Throwable $exception): void
    {
        // Pattern AutoCloseEmptySeances (#209) : failed() est appelée hors
        // container (aucune injection possible) — résolution explicite.
        app(CaughtExceptionLog::class)->error('[DetectDisconnectedParticipants] Job échoué', $exception);
    }
}
