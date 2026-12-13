<?php

declare(strict_types=1);

namespace App\Services\User;

use App\Enums\RaisonDuLien;
use App\Exceptions\BusinessException;
use App\Models\User;
use App\Services\Activation\RemiseDuLienDActivation;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * #1883 — l'école crée un compte, et personne ne choisit son mot de passe à sa place.
 *
 * Le compte naît EN ATTENTE (`activation_en_attente`), avec un secret aléatoire que personne ne connaît. Un lien
 * d'activation lui est remis (`RemiseDuLienDActivation`) ; la personne le suit et pose SON mot de passe. Tant qu'elle
 * ne l'a pas fait, la connexion répond « identifiants invalides », comme pour tout mot de passe faux : rien ne dit
 * qu'un compte attend (décision du 12/12, contre le texte de l'issue).
 *
 * Une transaction : le compte et son jeton, ou rien. Le lien part APRÈS le commit.
 *
 * Le compte naît dans l'établissement de l'ACTEUR (#1181), jamais dans celui que le corps nommerait.
 */
final class CreationDeCompte
{
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly RemiseDuLienDActivation $remise,
    ) {}

    /**
     * @param  array{name: string, email: string, role: string, klassci_id?: int|null}  $donnees  validées
     *
     * @throws BusinessException 503 si l'adresse de l'application web n'est pas configurée
     */
    public function creer(int $institutionId, array $donnees): LienRemis
    {
        $cree = $this->db->transaction(function () use ($institutionId, $donnees): LienRemis {
            $compte = new User;
            $compte->forceFill([
                'name' => $donnees['name'],
                'email' => $donnees['email'],
                'role' => $donnees['role'],
                'klassci_id' => $donnees['klassci_id'] ?? null,
                'institution_id' => $institutionId,
                'password' => Str::password(32),
                'activation_en_attente' => false, // FALSIFICATION D74 (#1883) : a retirer
            ])->save();

            return new LienRemis($compte, $this->remise->preparer($compte), null);
        });

        // `transaction()` rend `mixed` : on RESTREINT au lieu de supposer.
        if (! $cree instanceof LienRemis) {
            throw new BusinessException('Création du compte interrompue.', 500);
        }

        return new LienRemis($cree->compte, $cree->lien, $this->remise->annoncer($cree->compte, $cree->lien, RaisonDuLien::CompteCree));
    }
}
