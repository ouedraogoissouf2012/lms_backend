<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Enums\Permission;
use App\Models\User;
use App\Services\Activation\SuiviDeLEnvoi;
use App\Services\Autorisation\DroitsDuCompte;
use App\Services\User\LienRemis;

/**
 * #1883 — ce que l'API dit d'un lien d'activation qu'elle vient de remettre à un compte (création, renvoi).
 *
 * - `activation_en_attente` : le compte attend son activation ;
 * - `activation_envoyee_a` : l'adresse à laquelle le lien part, `null` s'il ne part pas ;
 * - `activation_envoi` : l'état de cet envoi ({@see EnvoiDuLienEnVue}), relu sur le jeton ;
 * - `activation_url` : le lien de SECOURS. Quiconque le tient peut poser le mot de passe à la place de la personne,
 *   ce que #1275 refuse au coordinateur. Il n'est donc rendu que si le lien NE PART PAS par courriel, et seulement à
 *   qui peut déjà définir un mot de passe (`comptes.mot_de_passe`, l'administration). Sinon `null`.
 */
final class LienRemisEnVue
{
    public function __construct(
        private readonly DroitsDuCompte $droits,
        private readonly SuiviDeLEnvoi $suivi,
    ) {}

    /** @return array{activation_en_attente: bool, activation_envoyee_a: string|null, activation_envoi: array{etat: string|null, le: string|null}, activation_url: string|null} */
    public function de(LienRemis $remis, User $acteur): array
    {
        $envoye = $remis->envoyeA !== null;

        return [
            'activation_en_attente' => $remis->compte->activation_en_attente,
            'activation_envoyee_a' => $remis->envoyeA,
            'activation_envoi' => EnvoiDuLienEnVue::de($this->suivi->lire($remis->lien->jetonId)),
            'activation_url' => ! $envoye && $this->droits->accorde($acteur, Permission::ComptesMotDePasse) ? $remis->lien->url : null,
        ];
    }
}
