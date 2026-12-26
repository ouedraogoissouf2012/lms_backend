<?php

declare(strict_types=1);

namespace App\Services\Visio\Recording;

use App\Enums\ConsentPurpose;
use LogicException;

/**
 * frontend_lms#913 (F1) — les consentements de plusieurs comptes, lus en UNE requête par
 * {@see RecordingConsentGuard::grantedByAccounts()}, et la règle qui les juge.
 *
 * La règle (#716, #1917) : le DERNIER consentement (par `id`) donné au plus tard à l'instant lu, propre
 * à la séance demandée ou sans séance, accordé et non retiré. Sans séance demandée : le dernier de tous.
 *
 * Un triplet que la lecture n'a pas couvert (compte, finalité ou séance non lus) lève une
 * {@see LogicException} : le prendre pour un refus cacherait l'oubli de l'appelant derrière une vidéo
 * masquée.
 */
final readonly class ConsentementsLus
{
    /**
     * @param  array<int, array<string, list<array{seance: int|null, accorde: bool}>>>  $lignes  par compte, puis par finalité, de la plus récente à la plus ancienne
     * @param  array<int, true>  $comptes  les comptes lus
     * @param  list<ConsentPurpose>  $finalites  les finalités lues
     * @param  array<int, true>|null  $seances  les séances lues ; `null` : toutes
     */
    public function __construct(
        private array $lignes,
        private array $comptes,
        private array $finalites,
        private ?array $seances,
    ) {}

    public function accorde(int $compte, ConsentPurpose $finalite, ?int $seance): bool
    {
        $this->doitAvoirLu($compte, $finalite, $seance);

        foreach ($this->lignes[$compte][$finalite->value] ?? [] as $ligne) {
            if ($seance === null || $ligne['seance'] === null || $ligne['seance'] === $seance) {
                return $ligne['accorde'];
            }
        }

        return false;
    }

    private function doitAvoirLu(int $compte, ConsentPurpose $finalite, ?int $seance): void
    {
        $seanceLue = $this->seances === null || ($seance !== null && isset($this->seances[$seance]));
        if (! isset($this->comptes[$compte]) || ! in_array($finalite, $this->finalites, true) || ! $seanceLue) {
            throw new LogicException(sprintf(
                'Consentement non lu : compte %d, finalité %s, séance %s.',
                $compte,
                $finalite->value,
                $seance ?? 'aucune',
            ));
        }
    }
}
