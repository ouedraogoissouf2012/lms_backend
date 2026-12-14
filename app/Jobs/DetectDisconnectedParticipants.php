<?php

namespace App\Jobs;

use App\Services\Visio\AttendanceLifecycleService;
use App\Support\Logging\CaughtExceptionLog;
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
     * Le SEUL détecteur d'inactivité (#1886) : toutes les 2 min (`routes/console.php`), il déconnecte les participants
     * sans signal depuis {@see AttendanceLifecycleService::SEUIL_INACTIVITE_MINUTES}, dans toutes les écoles.
     *
     * La requête, le seuil et la sortie (dernier signal ; sans heartbeat, l'arrivée) vivent dans le service, et
     * chaque déconnexion passe par son seul point de sortie, `disconnect()`, qui ferme aussi l'intervalle (#1885).
     */
    public function handle(LoggerInterface $logger, AttendanceLifecycleService $lifecycle): void
    {
        $logger->info('[DetectDisconnectedParticipants] Job terminé', [
            'participants_deconnectes' => $lifecycle->disconnectInactive(),
            'seuil_minutes' => AttendanceLifecycleService::SEUIL_INACTIVITE_MINUTES,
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
