<?php

declare(strict_types=1);

namespace App\Services\Klassci\Sync;

use App\Models\User;
use App\Services\Klassci\KlassciConfigResolver;
use App\Support\Logging\CaughtExceptionLog;
use Exception;
use Illuminate\Contracts\Cache\Repository as CacheRepository;

/**
 * Re-sync seulement si le compte a un jeton KLASSCI et des données périmées,
 * s'il n'est pas en recul après un échec, et si sa re-synchronisation a une
 * cible (#1248) : une école détachée (autonome, URL vidée ou changée, inactive)
 * n'appelle plus auth/me. La cible est définie au résolveur
 * ({@see KlassciConfigResolver::cibleDeSynchronisation()}), qui porte aussi la
 * règle de la priorité 1.
 *
 * Le recul est par compte : l'identifiant d'un compte est global, la clé ne
 * mêle donc jamais deux écoles. Sa durée (1 h par défaut) borne un compte en
 * échec à 24 appels par jour au lieu d'un par requête. La re-synchronisation
 * passive ne touche que des données d'affichage et d'audit (jamais `role`,
 * `email` ni `klassci_enseignant_id`) : une heure de plus sur une donnée
 * tolérée à 24 h ne change aucun droit. Un succès date le compte : l'entrée
 * de recul expire seule.
 *
 * #1912 — le recul n'est qu'un frein : une panne du cache ne coûte jamais la
 * requête. EnsureKlassciSync appelle la garde hors de toute protection (lecture
 * avant son `try`, écriture dans son `catch`) : une erreur du cache, en base en
 * production (indisponible, transaction refusée), en sortait et rendait un 500.
 * Lecture impossible : pas de re-synchronisation. Écriture impossible : l'échec
 * est journalisé, la requête continue.
 */
final class TokenPresentSyncGate implements KlassciSyncGate
{
    private const RECUL_PAR_DEFAUT = 3600;

    public function __construct(
        private readonly CacheRepository $cache,
        private readonly KlassciConfigResolver $cibles,
        private readonly CaughtExceptionLog $journal,
    ) {}

    public function shouldRefresh(User $user): bool
    {
        if ($user->isKlassciDataFresh()) {
            return false;
        }

        $token = $user->klassci_token;

        return is_string($token) && $token !== ''
            && $this->cibles->cibleDeSynchronisation($user) !== null
            && ! $this->enRecul($user);
    }

    public function refreshFailed(User $user): void
    {
        try {
            $this->cache->put($this->cleDeRecul($user), true, $this->dureeDuRecul());
        } catch (Exception $e) {
            $this->journal->warning("Recul de re-synchronisation KLASSCI non écrit pour user {$user->id}", $e);

            throw $e; // SONDE #1912 : la panne ressort de la garde
        }
    }

    /** Un recul illisible compte comme un recul : sans le savoir, on ne relance pas auth/me. */
    private function enRecul(User $user): bool
    {
        try {
            return $this->cache->has($this->cleDeRecul($user));
        } catch (Exception $e) {
            $this->journal->warning("Recul de re-synchronisation KLASSCI illisible pour user {$user->id}", $e);

            throw $e; // SONDE #1912 : la panne ressort de la garde
        }
    }

    private function cleDeRecul(User $user): string
    {
        return 'klassci:resync:recul:'.$user->id;
    }

    private function dureeDuRecul(): int
    {
        $valeur = config('services.klassci.resync_backoff_seconds', self::RECUL_PAR_DEFAUT);

        return is_numeric($valeur) && (int) $valeur > 0 ? (int) $valeur : self::RECUL_PAR_DEFAUT;
    }
}
