<?php

declare(strict_types=1);

namespace App\Services\Activation;

use App\Enums\EtatDeLEnvoi;
use App\Enums\RaisonDuLien;
use App\Exceptions\BusinessException;
use App\Jobs\EnvoyerLeLienDActivation;
use App\Models\User;
use App\Services\Mail\CanalDeCourriel;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Remettre un lien d'activation à un compte (#1620, #1882, #1883) : le SEUL chemin, quel que soit le parcours
 * (titulaire d'une école validée, compte créé par l'école, import, renvoi, « Mot de passe oublié » d'un compte en
 * attente).
 *
 * Deux temps, parce que la création du compte est transactionnelle :
 *
 * 1. {@see self::preparer()}, DANS la transaction : le jeton est émis (le précédent du compte est invalidé) et le lien
 *    est bâti. Si l'adresse du front manque, l'exception annule tout : aucun compte sans lien utilisable.
 * 2. {@see self::annoncer()}, APRÈS le commit : si le canal de courriel existe et que le compte a une adresse, l'état
 *    `en_file` est posé sur le jeton, puis la tâche part (`afterCommit()`). L'état est posé AVANT la mise en file :
 *    posé après, il écraserait celui qu'une file synchrone aurait déjà écrit.
 */
final class RemiseDuLienDActivation
{
    public function __construct(
        private readonly ActivationTokenService $jetons,
        private readonly ActivationLinkBuilder $liens,
        private readonly CanalDeCourriel $canal,
        private readonly Dispatcher $bus,
        private readonly SuiviDeLEnvoi $suivi,
    ) {}

    /** @throws BusinessException 503 si l'adresse de l'application web n'est pas configurée */
    public function preparer(User $compte): LienDActivationPrepare
    {
        $jeton = $this->jetons->emettre($compte, UsageDuJeton::Activation);

        return new LienDActivationPrepare($jeton->id, $this->liens->pour($jeton->clair));
    }

    /** @return string|null l'adresse à laquelle le lien part, `null` s'il ne part pas (pas de canal, pas d'adresse) */
    public function annoncer(User $compte, LienDActivationPrepare $lien, RaisonDuLien $raison): ?string
    {
        $cle = $compte->getKey();
        $ecole = $compte->institution_id;
        $adresse = $compte->email;

        if (! $this->canal->estDisponible() || ! is_int($cle) || ! is_int($ecole) || ! is_string($adresse) || $adresse === '') {
            return null;
        }

        $this->suivi->poser($lien->jetonId, EtatDeLEnvoi::EnFile);
        $this->bus->dispatch((new EnvoyerLeLienDActivation($cle, $ecole, $lien->url, $lien->jetonId, $raison))->afterCommit());

        return $adresse;
    }
}
