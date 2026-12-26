<?php

declare(strict_types=1);

namespace App\Services\Visio\Recording;

use App\Enums\ConsentPurpose;
use App\Models\Consent;
use App\Models\Seance;
use App\Models\User;
use DateTimeInterface;

/**
 * #716 — le consentement précède toujours tout enregistrement.
 */
final class RecordingConsentGuard
{
    public function allowsStart(Seance $seance, User $user, ?DateTimeInterface $at = null): bool
    {
        return $this->grantedAt($user, ConsentPurpose::Capture, $seance, $at);
    }

    public function grantedAt(
        User $user,
        ConsentPurpose $purpose,
        ?Seance $seance = null,
        ?DateTimeInterface $at = null,
    ): bool {
        return $this->grantedByAccount($user->id, $purpose, $seance?->id, $at);
    }

    /**
     * La même règle, lue par l'identifiant du compte et de la séance (#1917). Elle délègue à la forme
     * en lot : une seule règle ({@see ConsentementsLus}).
     */
    public function grantedByAccount(
        int $userId,
        ConsentPurpose $purpose,
        ?int $seanceId = null,
        ?DateTimeInterface $at = null,
    ): bool {
        return $this->grantedByAccounts([$userId], [$purpose], $seanceId === null ? null : [$seanceId], $at)
            ->accorde($userId, $purpose, $seanceId);
    }

    /**
     * frontend_lms#913 (F1) — la règle pour plusieurs comptes, finalités et séances, en UNE requête :
     * {@see ReglesDesEnregistrements} la lit pour toute une classe (décrochage, listes de chapitres).
     *
     * @param  list<int>  $userIds
     * @param  list<ConsentPurpose>  $purposes
     * @param  list<int>|null  $seanceIds  `null` : toutes séances confondues
     */
    public function grantedByAccounts(
        array $userIds,
        array $purposes,
        ?array $seanceIds,
        ?DateTimeInterface $at = null,
    ): ConsentementsLus {
        $lignes = [];
        if ($userIds !== [] && $purposes !== [] && $seanceIds !== []) {
            $query = Consent::query()
                ->whereIn('user_id', $userIds)
                ->whereIn('purpose', array_map(static fn (ConsentPurpose $p): string => $p->value, $purposes))
                ->where('granted_at', '<=', $at ?? now())
                ->orderByDesc('id');
            if ($seanceIds !== null) {
                $query->where(function ($q) use ($seanceIds): void {
                    $q->whereIn('seance_id', $seanceIds)->orWhereNull('seance_id');
                });
            }
            foreach ($query->get(['id', 'user_id', 'seance_id', 'purpose', 'granted', 'revoked_at']) as $consent) {
                // Entiers explicites : la règle compare les séances à l'identique, sous MySQL comme SQLite.
                $lignes[(int) $consent->user_id][$consent->purpose->value][] = [
                    'seance' => $consent->seance_id === null ? null : (int) $consent->seance_id,
                    'accorde' => $consent->granted === true && $consent->revoked_at === null,
                ];
            }
        }

        return new ConsentementsLus(
            $lignes,
            array_fill_keys($userIds, true),
            $purposes,
            $seanceIds === null ? null : array_fill_keys($seanceIds, true),
        );
    }

    /**
     * @param  array<string, mixed>|null  $evidence
     */
    public function record(
        User $subject,
        User $actor,
        ConsentPurpose $purpose,
        bool $granted,
        ?Seance $seance = null,
        ?array $evidence = null,
    ): Consent {
        return Consent::query()->create([
            'institution_id' => $subject->institution_id,
            'user_id' => $subject->id,
            'seance_id' => $seance?->id,
            'purpose' => $purpose,
            'granted' => $granted,
            'granted_at' => now(),
            'revoked_at' => $granted ? null : now(),
            'actor_user_id' => $actor->id,
            'evidence' => $evidence,
        ]);
    }

    /**
     * @return array{capture_teacher_view: bool, capture_screen_share: bool, capture_learner_tiles: bool, capture_learner_audio: bool}
     */
    public function defaultLayout(): array
    {
        /** @var array{capture_teacher_view: bool, capture_screen_share: bool, capture_learner_tiles: bool, capture_learner_audio: bool} $layout */
        $layout = config('visio.recording');

        return $layout;
    }
}
