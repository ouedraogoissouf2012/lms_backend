<?php

declare(strict_types=1);

namespace App\Services\Notification\Preferences;

use App\Models\PreferenceDeNotification;
use App\Models\User;
use LogicException;

/**
 * Les rappels de séance d'un compte sont-ils actifs (front#914, lms#1936, décision P8) ? Lu et écrit ICI seulement :
 * les Paramètres, le lien de désabonnement et l'envoi des rappels (R6) lisent la même ligne.
 *
 * - Sans ligne, les rappels sont actifs : la décision n'existe qu'une fois prise.
 * - Toute lecture et toute écriture sont bornées EXPLICITEMENT au compte et à son établissement : la porte de
 *   désabonnement est publique, aucun tenant n'y est posé, et le crochet de `BelongsToInstitution` laisserait la
 *   colonne nulle (#579).
 * - L'écriture est un `upsert` sur la clé unique du compte : deux décisions simultanées n'écrivent jamais deux lignes,
 *   la dernière arrivée l'emporte.
 */
final class PreferencesDeRappel
{
    public function actifs(User $compte): bool
    {
        $ligne = PreferenceDeNotification::query()->withoutGlobalScopes()
            ->where('institution_id', self::ecoleDe($compte))
            ->where('user_id', $compte->id)
            ->first(['id', 'rappels_de_seance']);

        return $ligne === null || $ligne->rappels_de_seance;
    }

    /**
     * La forme EN LOT de {@see actifs()}, pour les envois (R6) : parmi `$comptes` de l'école `$ecole`, ceux qui ont
     * coupé leurs rappels. Même règle : sans ligne, les rappels sont actifs.
     *
     * @param  list<int>  $comptes
     * @return list<int>
     */
    public function coupesParmi(int $ecole, array $comptes): array
    {
        $coupes = [];
        if ($comptes === []) {
            return $coupes;
        }

        $lignes = PreferenceDeNotification::query()->withoutGlobalScopes()
            ->where('institution_id', $ecole)
            ->whereIn('user_id', $comptes)
            ->where('rappels_de_seance', false)
            ->pluck('user_id');
        foreach ($lignes as $id) {
            if (is_numeric($id)) {
                $coupes[] = (int) $id;
            }
        }

        return $coupes;
    }

    /** @return bool la préférence enregistrée */
    public function regler(User $compte, bool $actifs): bool
    {
        // L'upsert d'Eloquent pose lui-même `created_at` et `updated_at`.
        PreferenceDeNotification::query()->withoutGlobalScopes()->upsert(
            [[
                'institution_id' => self::ecoleDe($compte),
                'user_id' => $compte->id,
                'rappels_de_seance' => $actifs,
            ]],
            ['user_id'],
            // L'établissement aussi : la ligne suit toujours celui du compte, que la lecture borne.
            ['institution_id', 'rappels_de_seance', 'updated_at'],
        );

        return $this->actifs($compte);
    }

    /**
     * Le réglage par le lien signé, sans connexion : le compte est lu par son seul identifiant (aucun tenant n'est
     * posé). Supprimé, ou sans établissement : `null`, rien n'est écrit.
     */
    public function reglerParLien(int $compteId, bool $actifs): ?bool
    {
        $compte = User::query()->withoutGlobalScope('institution')->find($compteId);

        return $compte instanceof User && is_numeric($compte->institution_id) ? $this->regler($compte, $actifs) : null;
    }

    /**
     * Un compte sans établissement n'a pas de rappels : les routes le refusent avant (`etablissement.requis` pour
     * les Paramètres, 404 pour le lien). L'atteindre ici est une faute de l'appelant.
     */
    private static function ecoleDe(User $compte): int
    {
        $ecole = $compte->institution_id;
        if (! is_numeric($ecole)) {
            throw new LogicException('Un compte sans établissement n\'a pas de préférence de rappel.');
        }

        return (int) $ecole;
    }
}
