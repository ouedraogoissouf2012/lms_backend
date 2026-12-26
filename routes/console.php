<?php

use App\Jobs\ArchiveOldSeances;
use App\Jobs\AutoCloseEmptySeances;
use App\Jobs\CleanOldEvaluations;
use App\Jobs\DetectDisconnectedParticipants;
use App\Jobs\FinalizeSeanceAttendances;
use App\Jobs\SyncKlassciSeances;
use App\Services\NotificationService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Planifier la synchronisation des séances Klassci toutes les 5 minutes
// Détecte les nouvelles séances et les séances supprimées de Klassci
Schedule::job(new SyncKlassciSeances, 'low')
    ->everyFiveMinutes()
    ->name('sync-klassci-seances')
    ->withoutOverlapping()
    ->onOneServer();

// L'archivage des séances disparues de KLASSCI n'a PAS de planification propre :
// il est porté par le cycle de `SyncKlassciSeances` ci-dessus, via
// `TenantArchiveCoordinator` → `StaleSeanceArchiver` (critère `synced_at`, #582).
// Le job `CleanObsoleteSeances` (#516) qui occupait cette place a été retiré :
// il sondait `GET seances/{id}`, une route inexistante chez KLASSCI dont le 404
// systématique était lu comme une suppression confirmée.

// Planifier l'archivage des vieilles séances tous les jours à 2h du matin
// Archive les séances > 2 semaines après leur date
Schedule::job(new ArchiveOldSeances, 'low')
    ->dailyAt('02:00')
    ->name('archive-old-seances')
    ->withoutOverlapping()
    ->onOneServer();

// #705 — évaluations dont date_evaluation a 7+ jours, sans copie
// en_cours/soumis/corrige. Une terminee du jour n'est pas touchée.
Schedule::job(new CleanOldEvaluations, 'low')
    ->dailyAt('03:00')
    ->name('clean-old-evaluations')
    ->withoutOverlapping()
    ->onOneServer();

// Planifier les notifications d'évaluations approchantes
// Envoie un rappel aux étudiants 24h avant chaque évaluation
// #1247 : un seul serveur, sinon deux conteneurs vérifient puis créent le même rappel.
Schedule::command('evaluations:notify-upcoming --hours=24')
    ->dailyAt('08:00')
    ->name('notify-upcoming-evaluations')
    ->withoutOverlapping()
    ->onOneServer();

// lms#1936 (R6) — Rappels de séance par courriel. Chaque minute : un rappel est dû de
// son échéance à 10 min après, jamais à partir du début de la séance. La prise par la
// clé unique d'`envois_de_rappel` garantit un seul envoi ; le verrou n'en est que la
// première ligne. Sans canal de courriel, rien n'est pris.
Schedule::command('seances:rappeler')
    ->everyMinute()
    ->name('rappeler-les-seances')
    ->withoutOverlapping()
    ->onOneServer();

// Planifier le nettoyage des anciennes notifications lues
// Supprime les notifications lues de plus de 30 jours pour alléger la base
Schedule::call(function () {
    app(NotificationService::class)->cleanupOldNotifications(30);
})
    ->weekly()
    ->sundays()
    ->at('04:00')
    ->name('cleanup-old-notifications');

// Planifier la détection des participants déconnectés (via heartbeat)
// Marque comme 'disconnected' les participants inactifs depuis 5+ minutes
// Permet de gérer les déconnexions involontaires (fermeture onglet, crash, etc.)
Schedule::job(new DetectDisconnectedParticipants, 'high')
    ->everyTwoMinutes()
    ->name('detect-disconnected-participants')
    ->withoutOverlapping()
    ->onOneServer();

// Planifier la finalisation automatique des présences après fin des séances
// Marque comme 'disconnected' les participants des séances terminées depuis 30+ minutes
// Calcule automatiquement la durée de participation pour les oublieux
Schedule::job(new FinalizeSeanceAttendances, 'low')
    ->everyTenMinutes()
    ->name('finalize-seance-attendances')
    ->withoutOverlapping()
    ->onOneServer();

// Planifier la fermeture automatique des séances visio vides ou abandonnées (#369)
// Le job existait mais n'était PAS planifié — origine des incidents « visios
// jamais fermées » (DIAGNOSTIC_HEARTBEAT_PROBLEM.md, ANALYSE_SEANCES_OBSOLETES.md).
// Fréquence 5 min = plus petit seuil des règles de fermeture (enseignant
// déconnecté 5 min / tous déconnectés 10 min / aucun participant 30 min) :
// latence de détection max = seuil + 5 min, proportionnée sans sur-scanner.
Schedule::job(new AutoCloseEmptySeances, 'high')
    ->everyFiveMinutes()
    ->name('auto-close-empty-seances')
    ->withoutOverlapping()
    ->onOneServer();

// Purge quotidienne du journal d'audit au-delà du seuil de rétention (#215).
// Le journal est append-only ; ceci est le seul mécanisme de suppression.
Schedule::command('audit:purge')
    ->dailyAt('03:30')
    ->name('purge-audit-logs')
    ->withoutOverlapping()
    ->onOneServer();

// Rétention RGPD des enregistrements visio (#461). L'application est
// explicite afin qu'une invocation manuelle sans --apply reste sans effet.
Schedule::command('recordings:purge --apply')
    ->dailyAt('03:45')
    ->name('purge-visio-recordings')
    ->withoutOverlapping()
    ->onOneServer();

// Rétention des chapitres mis à la corbeille (#674). Même contrat que
// ci-dessus : `--apply` explicite, pour qu'une invocation manuelle nue reste
// une simulation.
//
// APRÈS la rétention visio, délibérément. Un chapitre engendré par un
// enregistrement appartient à cette dernière tant qu'une ligne
// `seance_recordings` le référence ; la laisser passer en premier libère au
// même cycle les chapitres dont l'enregistrement vient d'expirer, au lieu
// d'attendre le lendemain.
Schedule::command('chapters:purge --apply')
    ->dailyAt('03:50')
    ->name('purge-trashed-chapters')
    ->withoutOverlapping()
    ->onOneServer();

// #1659 — Durée de conservation des demandes d'inscription (loi 2013-450) : une
// OBLIGATION, donc planifiée, comme les chapitres et les enregistrements.
Schedule::command('admissions:purge --apply')
    ->dailyAt('04:10')
    ->name('purge-demandes-inscription')
    ->withoutOverlapping()
    ->onOneServer();

// #1705 — Comptes supprimés, à la durée du tableau des durées
// (`config/conservation.php`). Un compte qui porte une preuve de consentement
// est épargné, sa raison journalisée (#1827). La purge d'une ÉCOLE reste
// manuelle (`purge:run institutions`), par décision : `purge:run` n'est jamais
// planifiée.
Schedule::command('comptes:purge --apply')
    ->dailyAt('03:55')
    ->name('purge-comptes-supprimes')
    ->withoutOverlapping()
    ->onOneServer();

// #514 + #680 — Filets de sécurité. Un enregistrement peut se figer de deux
// façons, et les deux conservent `active_lock_key`, donc BLOQUENT tout nouvel
// enregistrement de la séance :
//   · `Processing` (#514) — arrêté, mais aucun webhook fournisseur ne l'a
//     finalisé (cf. #204) ;
//   · `Recording` (#680) — jamais arrêté, l'enseignant ayant fermé son onglet
//     sans cliquer « Arrêter ». Constaté en production le 2026-09-02.
// Les deux passent à `Failed`, ce qui reflète un état honnête et rend le verrou.
Schedule::command('recordings:fail-stale')
    ->everyThirtyMinutes()
    ->name('fail-stale-recordings')
    ->withoutOverlapping()
    ->onOneServer();

// #502 — Filet de sécurité serveur : une tentative de quiz chronométrée abandonnée
// (l'étudiant ferme l'onglet sans re-poller checkTimeRemaining/saveProgress) resterait
// `in_progress` indéfiniment (réponses partielles non gradées, lignes orphelines). Ce
// janitor finalise et soumet automatiquement les tentatives expirées.
Schedule::command('quiz:expire-attempts')
    ->everyFiveMinutes()
    ->name('expire-quiz-attempts')
    ->withoutOverlapping()
    ->onOneServer();

// Sonde de joignabilité KLASSCI (#744) — relève le temps de CONNEXION vers
// chaque API KLASSCI active.
//
// L'hébergeur de KLASSCI avale les SYN par salves puis relâche. Pour instruire
// une mise en liste blanche, il réclame des horodatages précis : sans ce relevé
// de fond, « ça marche parfois » reste invérifiable. Le disjoncteur, lui, ne
// trace que les incidents déjà graves.
//
// Toutes les 10 minutes : assez dense pour caractériser des salves de quelques
// minutes, assez espacé pour ne pas devenir soi-même une source de connexions
// — ce serait alimenter la cause qu'on mesure.
Schedule::command('klassci:probe')
    ->everyTenMinutes()
    ->name('klassci-reachability-probe')
    ->withoutOverlapping()
    ->onOneServer();

// Battement de vie du scheduler (#369) — marqueur cache lu par
// `scheduler:healthcheck` pour détecter un cron mort en < 10 min.
// Chaque minute : c'est la granularité du cron `schedule:run` lui-même.
Schedule::command('scheduler:heartbeat')
    ->everyMinute()
    ->name('scheduler-heartbeat');

// Healthcheck cPanel-safe de la queue database (#379) — pas de Redis requis.
// Échoue si failed_jobs > 0, si trop de jobs attendent, ou si le plus vieux
// job pending dépasse le seuil. Succès silencieux ; incident loggé + exit 1.
Schedule::command('queue:healthcheck --max-pending=1000 --max-age-minutes=5 --max-failed=0 --max-worker-heartbeat-minutes=5')
    ->everyFiveMinutes()
    ->name('queue-healthcheck')
    ->withoutOverlapping();

// Worker de queue pour mutualisé cPanel (#369) — pas de Supervisor disponible,
// donc pas de démon `queue:work` permanent. Stratégie : drainer la table `jobs`
// chaque minute puis rendre la main (--stop-when-empty).
//   --max-time=55     : borne le drain sous le tick d'1 min (l'hébergeur
//                       mutualisé tue les process longs).
//   runInBackground   : le drain ne doit pas bloquer les autres tâches du
//                       même tick `schedule:run`.
//   withoutOverlapping(10) : verrou à expiration COURTE — si le process est
//                       tué net (kill -9 hébergeur), le verrou par défaut
//                       (24 h) gèlerait la queue ; 10 min = auto-guérison.
Schedule::command('queue:drain')
    ->everyMinute()
    ->name('queue-worker')
    ->withoutOverlapping(10)
    ->onOneServer()
    ->runInBackground();
