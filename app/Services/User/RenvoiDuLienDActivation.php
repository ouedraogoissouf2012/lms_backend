<?php

declare(strict_types=1);

namespace App\Services\User;

use App\Enums\RaisonDuLien;
use App\Exceptions\BusinessException;
use App\Models\ActivationToken;
use App\Models\User;
use App\Services\Activation\LienDActivationPrepare;
use App\Services\Activation\RemiseDuLienDActivation;
use Illuminate\Database\DatabaseManager;

/**
 * #1883 — « Renvoyer le lien d'activation » d'un compte qui attend encore son activation.
 *
 * - Un compte déjà activé n'a pas de lien à recevoir : 409 (`account_already_active`). Son mot de passe se change
 *   ailleurs (#1275, #808).
 * - Un nouveau jeton INVALIDE l'ancien (`ActivationTokenService::emettre()`) : un lien égaré cesse de valoir. Il porte
 *   son propre état d'envoi (#1882).
 * - Anti-bombardement PAR COMPTE : un lien émis pour ce compte il y a moins de
 *   `activation.renvoi_intervalle_minutes` suffit, 429 (`activation_link_recently_sent`). La limite nommée de la route
 *   borne l'ACTEUR ; celle-ci protège la boîte de la PERSONNE, qu'aucun acteur ne doit pouvoir inonder.
 */
final class RenvoiDuLienDActivation
{
    public const DEJA_ACTIF = 'account_already_active';

    public const TROP_TOT = 'activation_link_recently_sent';

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly RemiseDuLienDActivation $remise,
    ) {}

    /** @throws BusinessException */
    public function renvoyer(User $compte): LienRemis
    {
        if (! $compte->activation_en_attente) {
            throw new BusinessException('Ce compte est déjà activé : il n\'a plus de lien d\'activation.', 409, reason: self::DEJA_ACTIF);
        }

        if ($this->lienRecent($compte)) {
            throw new BusinessException('Un lien vient d\'être envoyé à ce compte. Réessayez dans quelques minutes.', 429, reason: self::TROP_TOT);
        }

        // Invalider l'ancien jeton et émettre le nouveau : les deux, ou aucun.
        $lien = $this->db->transaction(fn (): LienDActivationPrepare => $this->remise->preparer($compte));

        if (! $lien instanceof LienDActivationPrepare) {
            throw new BusinessException('Renvoi du lien interrompu.', 500);
        }

        return new LienRemis($compte, $lien, $this->remise->annoncer($compte, $lien, RaisonDuLien::CompteCree));
    }

    private function lienRecent(User $compte): bool
    {
        $intervalle = config('activation.renvoi_intervalle_minutes', 2);
        $minutes = is_int($intervalle) && $intervalle > 0 ? $intervalle : 2;

        return ActivationToken::query()
            ->where('user_id', $compte->getKey())
            ->where('created_at', '>', now()->subMinutes($minutes))
            ->exists();
    }
}
